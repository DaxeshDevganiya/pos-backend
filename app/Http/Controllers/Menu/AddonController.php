<?php

namespace App\Http\Controllers\Menu;

use App\Models\Addon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class AddonController extends MenuResourceController
{
    protected string $model = Addon::class;

    protected string $entity = 'addon';

    protected function rules(Request $request, ?Model $model): array
    {
        $req = $model ? 'sometimes' : 'required';

        return [
            'addon_group_id' => [$req, 'integer', $this->owned('addon_groups')],
            'name' => [$req, 'string', 'max:80'],
            'price' => ['sometimes', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
        ];
    }

    protected function filter(Builder $query, Request $request): void
    {
        $request->filled('addon_group_id') && $query->where('addon_group_id', (int) $request->input('addon_group_id'));
    }
}
