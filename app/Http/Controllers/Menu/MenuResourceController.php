<?php

namespace App\Http\Controllers\Menu;

use App\Http\Controllers\Controller;
use App\Services\ActivityLogger;
use App\Services\Entitlements;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Shared CRUD for tenant-owned menu tables. Reads go through the tenant scope, so ids from another
 * tenant are simply not found (404). Every write is logged as menu.{entity}_{created|updated|deleted}.
 */
abstract class MenuResourceController extends Controller
{
    /** @var class-string<Model> */
    protected string $model;

    /** Log name, e.g. "item" -> menu.item_created */
    protected string $entity;

    /** @var array<int, string> validated keys that are not columns */
    protected array $extra = [];

    public function __construct(protected readonly ActivityLogger $activity, protected readonly Entitlements $entitlements) {}

    /** @return array<string, mixed> */
    abstract protected function rules(Request $request, ?Model $model): array;

    public function index(Request $request): JsonResponse
    {
        $query = $this->model::query();
        $this->filter($query, $request);

        return response()->json(['data' => $query->orderBy('id')->get()->map(fn (Model $m) => $this->present($m))->values()]);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->present($this->find($id))]);
    }

    public function store(Request $request): JsonResponse
    {
        $rules = $this->rules($request, null);
        $table = (new $this->model)->getTable();

        if (in_array('client_uuid', (new $this->model)->getFillable(), true)) {
            $rules['client_uuid'] = ['nullable', 'uuid', Rule::unique($table, 'client_uuid')->where('tenant_id', TenantContext::current())];
        }

        $data = $request->validate($rules);
        $model = DB::transaction(fn () => $this->persist(new $this->model, $data));
        $this->activity->log("menu.{$this->entity}_created", $this->summary($model), $model);

        return response()->json(['data' => $this->present($model)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $model = $this->find($id);
        $data = $request->validate($this->rules($request, $model));
        $before = $model->getAttributes();

        DB::transaction(fn () => $this->persist($model, $data));
        $changes = array_keys(Arr::except($model->getChanges(), ['updated_at']));

        $this->activity->log("menu.{$this->entity}_updated", $this->summary($model) + ['fields' => $changes], $model);
        $this->afterUpdate($model, $before);

        return response()->json(['data' => $this->present($model)]);
    }

    public function destroy(string $id): JsonResponse
    {
        $model = $this->find($id);
        $this->guardDelete($model);
        DB::transaction(fn () => $this->remove($model));
        $this->activity->log("menu.{$this->entity}_deleted", $this->summary($model), $model);

        return response()->json(['ok' => true]);
    }

    protected function find(string $id): Model
    {
        return $this->model::query()->findOrFail($id);
    }

    /** @param Builder<Model> $query */
    protected function filter(Builder $query, Request $request): void {}

    /** @param array<string, mixed> $data */
    protected function persist(Model $model, array $data): Model
    {
        $model->fill(Arr::except($data, $this->extra));

        if (! $model->exists && in_array('client_uuid', $model->getFillable(), true) && ! $model->getAttribute('client_uuid')) {
            $model->setAttribute('client_uuid', (string) Str::uuid7());
        }

        $model->save();

        return $model;
    }

    protected function remove(Model $model): void
    {
        $model->delete();
    }

    protected function guardDelete(Model $model): void {}

    /** @param array<string, mixed> $before */
    protected function afterUpdate(Model $model, array $before): void {}

    /** @return array<string, mixed> */
    protected function present(Model $model): array
    {
        return $model->toArray();
    }

    /** @return array<string, mixed> */
    protected function summary(Model $model): array
    {
        return ['name' => $model->getAttribute('name') ?? $model->getAttribute('label')];
    }

    /** exists rule limited to this tenant's live rows */
    protected function owned(string $table, bool $softDeletes = true): Exists
    {
        $rule = Rule::exists($table, 'id')->where('tenant_id', TenantContext::current());

        return $softDeletes ? $rule->whereNull('deleted_at') : $rule;
    }

    /** Pull clients replace an item's combos/add-on groups when the item changes, so bump it. */
    protected function touchItems(int ...$ids): void
    {
        $ids && DB::table('items')->whereIn('id', $ids)->where('tenant_id', TenantContext::current())->update(['updated_at' => now()]);
    }
}
