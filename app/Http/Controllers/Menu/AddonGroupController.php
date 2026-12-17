<?php

namespace App\Http\Controllers\Menu;

use App\Models\Addon;
use App\Models\AddonGroup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AddonGroupController extends MenuResourceController
{
    protected string $model = AddonGroup::class;

    protected string $entity = 'addon_group';

    protected function rules(Request $request, ?Model $model): array
    {
        $req = $model ? 'sometimes' : 'required';

        return [
            'name' => [$req, 'string', 'max:80'],
            'min_select' => ['sometimes', 'integer', 'min:0', 'max:255'],
            'max_select' => ['sometimes', 'integer', 'min:1', 'max:255'],
        ];
    }

    protected function persist(Model $model, array $data): Model
    {
        $model->fill($data);

        if ((int) ($model->getAttribute('max_select') ?? 1) < (int) ($model->getAttribute('min_select') ?? 0)) {
            throw ValidationException::withMessages(['max_select' => 'Max select must be at least min select.']);
        }

        return parent::persist($model, $data);
    }

    protected function remove(Model $model): void
    {
        $items = DB::table('item_addon_groups')->where('addon_group_id', $model->getKey())->pluck('item_id')->all();
        DB::table('item_addon_groups')->where('addon_group_id', $model->getKey())->delete();
        Addon::where('addon_group_id', $model->getKey())->delete();
        $model->delete();
        $this->touchItems(...$items);
    }
}
