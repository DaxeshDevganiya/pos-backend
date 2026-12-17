<?php

namespace App\Http\Controllers\Menu;

use App\Models\TaxRate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class TaxRateController extends MenuResourceController
{
    protected string $model = TaxRate::class;

    protected string $entity = 'tax_rate';

    protected function rules(Request $request, ?Model $model): array
    {
        $req = $model ? 'sometimes' : 'required';

        return [
            'name' => [$req, 'string', 'max:60'],
            'rate' => [$req, 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'is_inclusive' => ['sometimes', 'boolean'],
            'is_default' => ['sometimes', 'boolean'],
        ];
    }

    protected function persist(Model $model, array $data): Model
    {
        parent::persist($model, $data);

        // Only one default; update one-by-one so pull sees the change in updated_at.
        if ($model->getAttribute('is_default')) {
            TaxRate::where('is_default', true)->whereKeyNot($model->getKey())->get()->each->update(['is_default' => false]);
        }

        return $model;
    }
}
