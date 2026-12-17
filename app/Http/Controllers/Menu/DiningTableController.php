<?php

namespace App\Http\Controllers\Menu;

use App\Models\DiningTable;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DiningTableController extends MenuResourceController
{
    protected string $model = DiningTable::class;

    protected string $entity = 'table';

    protected function rules(Request $request, ?Model $model): array
    {
        $req = $model ? 'sometimes' : 'required';
        $outlet = $request->input('outlet_id', $model?->getAttribute('outlet_id'));

        return [
            'outlet_id' => [$req, 'integer', $this->owned('outlets')],
            'label' => [$req, 'string', 'max:20', Rule::unique('dining_tables', 'label')
                ->where('tenant_id', TenantContext::current())->where('outlet_id', $outlet)->whereNull('deleted_at')->ignore($model?->getKey())],
            'seats' => ['nullable', 'integer', 'min:1', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    protected function filter(Builder $query, Request $request): void
    {
        $outlet = $request->input('outlet_id', $request->attributes->get('outlet_id'));
        $outlet && $query->where('outlet_id', (int) $outlet);
    }

    protected function persist(Model $model, array $data): Model
    {
        // QR table ordering is a Pro feature: only then does a table get a QR token.
        if (! $model->exists && $this->entitlements->allows((int) TenantContext::current(), 'qr_ordering')) {
            $model->setAttribute('qr_token', Str::random(32));
        }

        return parent::persist($model, $data);
    }
}
