<?php

namespace App\Http\Controllers\Menu;

use App\Exceptions\ApiException;
use App\Models\Category;
use App\Models\Item;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class CategoryController extends MenuResourceController
{
    protected string $model = Category::class;

    protected string $entity = 'category';

    protected function rules(Request $request, ?Model $model): array
    {
        $req = $model ? 'sometimes' : 'required';

        return [
            'name' => [$req, 'string', 'max:120'],
            'sort' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'tax_rate_id' => ['nullable', 'integer', $this->owned('tax_rates')],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    protected function guardDelete(Model $model): void
    {
        if (Item::where('category_id', $model->getKey())->exists()) {
            throw new ApiException('category_not_empty', 'Move or delete the items in this category first.', 409);
        }
    }
}
