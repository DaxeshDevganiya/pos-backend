<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Menu\MenuResourceController;
use App\Models\LoyaltyRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LoyaltyRuleController extends MenuResourceController
{
    protected string $model = LoyaltyRule::class;

    protected string $entity = 'loyalty_rule';

    protected ?string $eventPrefix = 'loyalty.rule';

    protected function rules(Request $request, ?Model $model): array
    {
        $type = $request->input('type', $model?->getAttribute('type')?->value);

        return [
            'type' => [$model ? 'sometimes' : 'required', Rule::in(['nth_visit_free', 'points_per_rupee', 'win_back'])],
            'config' => [$model ? 'sometimes' : 'required', 'array'],
            'is_active' => ['sometimes', 'boolean'],
        ] + match ($type) {
            'points_per_rupee' => ['config.rupees_per_point' => ['required_with:config', 'integer', 'min:1', 'max:100000']],
            'nth_visit_free' => ['config.n' => ['required_with:config', 'integer', 'min:2', 'max:1000'], 'config.item_id' => ['required_with:config', 'integer', $this->owned('items')]],
            'win_back' => ['config.days' => ['required_with:config', 'integer', 'min:1', 'max:365'], 'config.discount_pct' => ['required_with:config', 'numeric', 'min:1', 'max:100']],
            default => [],
        };
    }

    protected function summary(Model $model): array
    {
        return ['type' => $model->getAttribute('type')?->value, 'config' => $model->getAttribute('config')];
    }
}
