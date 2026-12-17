<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Http\Controllers\Menu\MenuResourceController;
use App\Models\Ingredient;
use App\Models\Item;
use App\Services\StockService;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Stock (Pro, feature stock): ingredients CRUD, recipes, purchases/wastage/counts and current levels. */
class StockController extends MenuResourceController
{
    protected string $model = Ingredient::class;

    protected string $entity = 'ingredient';

    protected ?string $eventPrefix = 'stock.ingredient';

    protected function rules(Request $request, ?Model $model): array
    {
        return [
            'name' => [$model ? 'sometimes' : 'required', 'string', 'max:120', Rule::unique('ingredients', 'name')
                ->where('tenant_id', TenantContext::current())->ignore($model?->getKey())],
            'unit' => [$model ? 'sometimes' : 'required', Rule::in(['g', 'kg', 'ml', 'l', 'pcs'])],
            'cost_per_unit' => ['nullable', 'numeric', 'min:0', 'max:99999999', 'decimal:0,4'],
            'reorder_level' => ['nullable', 'numeric', 'min:0', 'max:99999999', 'decimal:0,3'],
            'supplier_id' => ['nullable', 'integer', $this->owned('suppliers')],
        ];
    }

    protected function guardDelete(Model $model): void
    {
        if (DB::table('recipe_items')->where('ingredient_id', $model->getKey())->exists()) {
            throw new ApiException('ingredient_in_use', 'Remove this ingredient from recipes first.', 409);
        }
    }

    /** Current levels for the outlet, with a low flag. */
    public function levels(Request $request): JsonResponse
    {
        $outlet = $this->outletId($request);
        $rows = Ingredient::query()->leftJoin('outlet_stock', fn ($j) => $j->on('outlet_stock.ingredient_id', '=', 'ingredients.id')->where('outlet_stock.outlet_id', $outlet))
            ->orderBy('ingredients.name')->get(['ingredients.id', 'ingredients.name', 'ingredients.unit', 'ingredients.reorder_level', DB::raw('coalesce(outlet_stock.qty_on_hand, 0) as qty_on_hand')])
            ->map(fn ($r) => $r->toArray() + ['low' => $r->reorder_level !== null && (float) $r->getAttribute('qty_on_hand') < (float) $r->reorder_level]);

        return response()->json(['data' => $rows]);
    }

    /**
     * purchase (+qty), wastage (qty taken out), adjustment (signed qty) or count (counted_qty: sets the level).
     */
    public function move(Request $request, StockService $stock): JsonResponse
    {
        $tenant = (int) TenantContext::current();
        $data = $request->validate([
            'type' => ['required', Rule::in(['purchase', 'wastage', 'adjustment', 'count'])],
            'ingredient_id' => ['required', 'integer', $this->owned('ingredients')],
            'qty' => ['required_unless:type,count', 'nullable', 'numeric', 'decimal:0,3', 'between:-99999999,99999999'],
            'counted_qty' => ['required_if:type,count', 'nullable', 'numeric', 'min:0', 'decimal:0,3', 'max:99999999'],
            'reason' => ['nullable', 'string', 'max:120'],
            'supplier_bill_id' => ['nullable', 'integer', Rule::exists('supplier_bills', 'id')->where('tenant_id', $tenant)],
        ]);
        $outlet = $this->outletId($request);
        $ing = (int) $data['ingredient_id'];

        $qty = DB::transaction(function () use ($data, $stock, $tenant, $outlet, $ing) {
            DB::table('ingredients')->where('id', $ing)->lockForUpdate()->first();
            [$type, $qty] = match ($data['type']) {
                'purchase' => ['purchase', abs((float) $data['qty'])],
                'wastage' => ['wastage', -abs((float) $data['qty'])],
                'adjustment' => ['adjustment', (float) $data['qty']],
                default => ['adjustment', (float) $data['counted_qty'] - $stock->onHand($tenant, $outlet, $ing)],
            };
            $ref = isset($data['supplier_bill_id']) ? ['supplier_bill', (int) $data['supplier_bill_id']] : [null, null];
            $stock->move($tenant, $outlet, $ing, $type, $qty, ...$ref);

            return $qty;
        });

        $event = ['purchase' => 'stock.purchased', 'wastage' => 'stock.wasted'][$data['type']] ?? 'stock.adjusted';
        $this->activity->log($event, ['ingredient_id' => $ing, 'qty' => round($qty, 3), 'reason' => $data['reason'] ?? null], null, ['outlet_id' => $outlet]);

        return response()->json(['data' => ['ingredient_id' => $ing, 'qty_on_hand' => $stock->onHand($tenant, $outlet, $ing)]], 201);
    }

    public function recipe(string $itemId): JsonResponse
    {
        $item = Item::findOrFail($itemId);

        return response()->json(['data' => DB::table('recipe_items')->where('tenant_id', TenantContext::current())->where('item_id', $item->id)->get()]);
    }

    /** Replaces the recipe of an item (or one of its variants). */
    public function setRecipe(Request $request, string $itemId): JsonResponse
    {
        $tenant = (int) TenantContext::current();
        $item = Item::findOrFail($itemId);
        $data = $request->validate([
            'variant_id' => ['nullable', 'integer', Rule::exists('item_variants', 'id')->where('tenant_id', $tenant)->where('item_id', $item->id)],
            'ingredients' => ['present', 'array', 'max:50'],
            'ingredients.*.ingredient_id' => ['required', 'integer', 'distinct', $this->owned('ingredients')],
            'ingredients.*.qty' => ['required', 'numeric', 'gt:0', 'decimal:0,3', 'max:99999'],
        ]);
        $variant = $data['variant_id'] ?? null;

        DB::transaction(function () use ($tenant, $item, $variant, $data) {
            DB::table('recipe_items')->where('tenant_id', $tenant)->where('item_id', $item->id)
                ->when($variant, fn ($q) => $q->where('variant_id', $variant), fn ($q) => $q->whereNull('variant_id'))->delete();
            DB::table('recipe_items')->insert(array_map(fn ($r) => [
                'tenant_id' => $tenant, 'item_id' => $item->id, 'variant_id' => $variant,
                'ingredient_id' => $r['ingredient_id'], 'qty' => $r['qty'],
            ], $data['ingredients']));
        });

        $this->activity->log('stock.recipe_set', ['item' => $item->name, 'variant_id' => $variant, 'ingredients' => count($data['ingredients'])], $item);

        return $this->recipe($itemId);
    }
}
