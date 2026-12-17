<?php

namespace App\Http\Controllers\Menu;

use App\Models\ItemVariant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class ItemVariantController extends MenuResourceController
{
    protected string $model = ItemVariant::class;

    protected string $entity = 'variant';

    protected function rules(Request $request, ?Model $model): array
    {
        $req = $model ? 'sometimes' : 'required';

        return [
            'item_id' => [$req, 'integer', $this->owned('items')],
            'label' => [$req, 'string', 'max:60'],
            'price' => [$req, 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
            'sort' => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ];
    }

    protected function filter(Builder $query, Request $request): void
    {
        $request->filled('item_id') && $query->where('item_id', (int) $request->input('item_id'));
    }

    protected function afterUpdate(Model $model, array $before): void
    {
        ItemController::checkPrice($model, $before['price'] ?? null, $this->activity);
    }
}
