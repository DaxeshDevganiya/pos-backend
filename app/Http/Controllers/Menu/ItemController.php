<?php

namespace App\Http\Controllers\Menu;

use App\Events\MenuPriceChanged;
use App\Models\Item;
use App\Services\ActivityLogger;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ItemController extends MenuResourceController
{
    protected string $model = Item::class;

    protected string $entity = 'item';

    protected array $extra = ['addon_group_ids'];

    protected function rules(Request $request, ?Model $model): array
    {
        $req = $model ? 'sometimes' : 'required';

        return [
            'category_id' => [$req, 'integer', $this->owned('categories')],
            'name' => [$req, 'string', 'max:150'],
            'short_code' => ['nullable', 'string', 'max:20'],
            'price' => [$req, 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
            'tax_rate_id' => ['nullable', 'integer', $this->owned('tax_rates')],
            'hsn_sac' => ['nullable', 'string', 'max:10'],
            'is_veg' => ['nullable', 'boolean'],
            'has_variants' => ['sometimes', 'boolean'],
            'track_stock' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'addon_group_ids' => ['sometimes', 'array'],
            'addon_group_ids.*' => ['integer', 'distinct', $this->owned('addon_groups')],
        ];
    }

    /** Out of stock / back in stock from the billing screen. */
    public function availability(Request $request, string $id): JsonResponse
    {
        $item = $this->find($id);
        $data = $request->validate(['is_active' => ['required', 'boolean']]);
        $item->update($data);
        $this->activity->log('menu.item_availability', ['item' => $item->getAttribute('name'), 'on' => (bool) $data['is_active']], $item);

        return response()->json(['data' => $this->present($item)]);
    }

    protected function filter(Builder $query, Request $request): void
    {
        $request->filled('category_id') && $query->where('category_id', (int) $request->input('category_id'));
    }

    protected function persist(Model $model, array $data): Model
    {
        parent::persist($model, $data);

        if (array_key_exists('addon_group_ids', $data)) {
            /** @var Item $model */
            $links = [];
            foreach ((array) $data['addon_group_ids'] as $groupId) {
                $links[(int) $groupId] = ['tenant_id' => $model->tenant_id];
            }
            $model->addonGroups()->sync($links);
            $model->touch();
        }

        return $model;
    }

    protected function afterUpdate(Model $model, array $before): void
    {
        self::checkPrice($model, $before['price'] ?? null, $this->activity);
    }

    /** Logs menu.price_changed; flags an alert when the move is bigger than the configured %. */
    public static function checkPrice(Model $model, mixed $old, ActivityLogger $activity): void
    {
        $new = $model->getAttribute('price');

        if ($old === null || Money::from((string) $old)->equals(Money::from((string) $new))) {
            return;
        }

        $oldP = Money::from((string) $old)->paise();
        $pct = $oldP === 0 ? 100.0 : round(abs(Money::from((string) $new)->paise() - $oldP) * 100 / $oldP, 2);
        $alert = $pct > (float) config('cafe.menu.price_alert_pct');

        $activity->log('menu.price_changed', [
            'item' => $model->getAttribute('name') ?? $model->getAttribute('label'),
            'old' => Money::from((string) $old)->toDecimal(), 'new' => Money::from((string) $new)->toDecimal(),
            'change_pct' => $pct, 'alert' => $alert,
        ], $model);

        if ($alert) {
            MenuPriceChanged::dispatch($model, Money::from((string) $old)->toDecimal(), Money::from((string) $new)->toDecimal(), $pct);
        }
    }

    protected function present(Model $model): array
    {
        $model->loadMissing(['variants', 'addonGroups']);

        return array_merge(collect($model->toArray())->except(['add_on_groups', 'addon_groups'])->all(), [
            'addon_group_ids' => $model->getRelation('addonGroups')->pluck('id')->all(),
        ]);
    }

    protected function summary(Model $model): array
    {
        return ['name' => $model->getAttribute('name'), 'price' => $model->getAttribute('price')];
    }
}
