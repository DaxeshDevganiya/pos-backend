<?php

namespace App\Http\Controllers\Menu;

use App\Models\Combo;
use App\Models\ItemVariant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ComboController extends MenuResourceController
{
    protected string $model = Combo::class;

    protected string $entity = 'combo';

    protected function rules(Request $request, ?Model $model): array
    {
        $req = $model ? 'sometimes' : 'required';

        return [
            'item_id' => [$req, 'integer', $this->owned('items')],
            'component_item_id' => [$req, 'integer', 'different:item_id', $this->owned('items')],
            'component_variant_id' => ['nullable', 'integer', $this->owned('item_variants')],
            'qty' => ['sometimes', 'numeric', 'gt:0', 'max:9999', 'decimal:0,3'],
        ];
    }

    protected function filter(Builder $query, Request $request): void
    {
        $request->filled('item_id') && $query->where('item_id', (int) $request->input('item_id'));
    }

    protected function persist(Model $model, array $data): Model
    {
        $oldItem = $model->getAttribute('item_id');
        $model->fill($data);

        $variant = $model->getAttribute('component_variant_id');
        if ($variant && ! ItemVariant::whereKey($variant)->where('item_id', $model->getAttribute('component_item_id'))->exists()) {
            throw ValidationException::withMessages(['component_variant_id' => 'The variant must belong to the component item.']);
        }

        $model->save();
        $this->touchItems(...array_filter([(int) $model->getAttribute('item_id'), (int) $oldItem]));

        return $model;
    }

    protected function remove(Model $model): void
    {
        $model->delete();
        $this->touchItems((int) $model->getAttribute('item_id'));
    }

    protected function summary(Model $model): array
    {
        return ['item_id' => $model->getAttribute('item_id'), 'component_item_id' => $model->getAttribute('component_item_id')];
    }
}
