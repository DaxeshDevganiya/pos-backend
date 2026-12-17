<?php

namespace App\Services\Sync;

use App\Enums\BillEventAction;
use App\Enums\SyncLogDirection;
use App\Jobs\DeductStock;
use App\Jobs\EvaluateLeakageRules;
use App\Jobs\UpdateDailySummaries;
use App\Jobs\UpdateItemDailySales;
use App\Models\Bill;
use App\Models\BillEvent;
use App\Models\CashDay;
use App\Models\Device;
use App\Models\Expense;
use App\Models\SyncLog;
use App\Services\LoyaltyService;
use App\Support\Money;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * POST /sync/push. Idempotent on (tenant_id, client_uuid): replaying a batch leaves the database unchanged.
 * Bills are immutable once synced, except that an `open` (held) bill may be replaced by its final version.
 * Corrections arrive as bill_events, whose effects (cancel/refund status, tab reversal) are derived here.
 */
class SyncPushService
{
    private int $tenantId;

    private Device $device;

    private string $now;

    /** @var array<int, array<string, mixed>> sync_logs.errors */
    private array $errors = [];

    /** @var array<string, true> business dates touched */
    private array $dates = [];

    /** @var array<int, int> */
    private array $stockBills = [];

    /** @var array<int, object> */
    private array $loyaltyBills = [];

    /** @var array<int, int> */
    private array $newEventIds = [];

    /** @var array<int, array<string, mixed>> activity_logs rows, inserted in one statement */
    private array $logs = [];

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function push(Device $device, array $payload, ?string $appVersion, ?string $ip): array
    {
        $started = microtime(true);
        $this->device = $device;
        $this->tenantId = $device->tenant_id;
        $this->now = now()->format('Y-m-d H:i:s');

        $results = [
            'bills' => $this->bills($payload['bills'] ?? []),
            'bill_events' => $this->events($payload['bill_events'] ?? []),
            'expenses' => $this->expenses($payload['expenses'] ?? []),
            'cash_days' => $this->cashDays($payload['cash_days'] ?? []),
        ];

        $flat = collect($results)->flatten(1);
        $in = $flat->count();
        $failed = $flat->where('status', 'rejected')->count();

        $this->flushLogs($appVersion, $ip);
        $device->forceFill(['last_sync_at' => now(), 'app_version' => $appVersion ?? $device->app_version])->save();
        SyncLog::create([
            'device_id' => $device->id, 'direction' => SyncLogDirection::Push, 'records_in' => $in,
            'records_ok' => $in - $failed, 'records_failed' => $failed, 'duration_ms' => (int) ((microtime(true) - $started) * 1000),
            'errors' => $this->errors ?: null, 'app_version' => $appVersion,
        ]);

        $this->dispatchJobs();

        return ['server_time' => now()->toIso8601String(), 'results' => $results];
    }

    // ---------------------------------------------------------------- bills

    /**
     * @param  array<int, mixed>  $bills
     * @return array<int, array<string, mixed>>
     */
    private function bills(array $bills): array
    {
        $results = [];
        $valid = [];

        foreach ($bills as $i => $bill) {
            [$clean, $errors] = BillPayload::validate($bill);
            if ($clean === null) {
                $results[$i] = $this->reject('bills', is_array($bill) ? ($bill['client_uuid'] ?? null) : null, $errors);

                continue;
            }
            $valid[$i] = $clean;
        }

        if ($valid !== []) {
            $refs = $this->loadRefs($valid);
            DB::transaction(function () use (&$results, $valid, $refs) {
                $this->storeBills($results, $valid, $refs);
            }, 3);
        }

        ksort($results);

        return array_values($results);
    }

    /**
     * @param  array<int, array<string, mixed>>  $results
     * @param  array<int, array<string, mixed>>  $valid
     * @param  array<string, mixed>  $refs
     */
    private function storeBills(array &$results, array $valid, array $refs): void
    {
        // Locking the keys (gap locks when absent) serialises concurrent pushes of the same bills.
        $existing = Bill::whereIn('client_uuid', array_column($valid, 'client_uuid'))->lockForUpdate()
            ->get(['id', 'client_uuid', 'status'])->keyBy('client_uuid');
        $takenNos = Bill::where('outlet_id', $this->device->outlet_id)->whereIn('bill_no', array_column($valid, 'bill_no'))
            ->pluck('client_uuid', 'bill_no');

        $insert = $replace = [];
        $seen = [];
        foreach ($valid as $i => $bill) {
            $uuid = $bill['client_uuid'];
            $current = $existing->get($uuid);

            if ($problem = $this->billProblem($bill, $refs, $takenNos, $seen)) {
                $results[$i] = $this->reject('bills', $uuid, $problem);

                continue;
            }
            $seen[$uuid] = true;
            $seen['no:'.$bill['bill_no']] = true;

            if ($current && ! ($current->status->value === 'open' && $bill['status'] !== 'open')) {
                $results[$i] = ['client_uuid' => $uuid, 'id' => $current->id, 'status' => 'duplicate'];

                continue;
            }

            $warnings = BillTotals::check($bill);
            if ($warnings) {
                $this->errors[] = ['entity' => 'bills', 'client_uuid' => $uuid, 'type' => 'total_mismatch', 'issues' => $warnings];
            }

            if ($current) {
                $replace[$i] = [$current, $bill];
            } else {
                $insert[$i] = $bill;
            }
            $results[$i] = array_filter(['client_uuid' => $uuid, 'status' => $current ? 'updated' : 'created', 'warnings' => $warnings ?: null]);
        }

        foreach ($this->writeBills($insert, $replace) as $i => $id) {
            $results[$i]['id'] = $id;
        }

        $this->applyEventEffects(array_merge(array_column($insert, 'client_uuid'), array_map(fn ($r) => $r[1]['client_uuid'], $replace)));
    }

    /**
     * @param  array<int, array<string, mixed>>  $insert
     * @param  array<int, array{0: Bill, 1: array<string, mixed>}>  $replace
     * @return array<int, int> payload index => bill id
     */
    private function writeBills(array $insert, array $replace): array
    {
        $ids = [];

        if ($insert) {
            DB::table('bills')->insert(array_map(fn ($b) => $this->billRow($b), array_values($insert)));
            $map = Bill::whereIn('client_uuid', array_column($insert, 'client_uuid'))->pluck('id', 'client_uuid');
            foreach ($insert as $i => $b) {
                $ids[$i] = (int) $map[$b['client_uuid']];
            }
        }

        foreach ($replace as $i => [$current, $b]) {
            $ids[$i] = $current->id;
            DB::table('bills')->where('id', $current->id)->update(Arr::except($this->billRow($b), ['created_at', 'client_uuid', 'tenant_id']));
            $itemIds = DB::table('bill_items')->where('bill_id', $current->id)->pluck('id');
            DB::table('bill_item_addons')->whereIn('bill_item_id', $itemIds)->delete();
            DB::table('bill_items')->where('bill_id', $current->id)->delete();
            DB::table('bill_payments')->where('bill_id', $current->id)->delete();
        }

        $all = $insert + array_map(fn ($r) => $r[1], $replace);
        $this->writeLines($all, $ids);

        foreach ($all as $i => $b) {
            $this->dates[$b['business_date']] = true;
            $this->stockBills[] = $ids[$i];
            if (in_array($b['status'], ['paid', 'tab'], true)) {
                $this->loyaltyBills[] = (object) ['id' => $ids[$i], 'customer_id' => $b['customer_id'] ?? null, 'total' => self::money($b['total']), 'status' => $b['status'], 'user_id' => $b['user_id']];
                $this->log('bill.completed', 'bills', $ids[$i], [
                    'bill_no' => $b['bill_no'], 'total' => self::money($b['total']),
                    'modes' => array_values(array_unique(array_column($b['payments'] ?? [], 'mode'))), 'items_count' => count($b['items']),
                ], $b['user_id'], $b['billed_at']);
            }
        }

        $this->chargeTabs($all, $ids);
        $this->countVisits($insert);

        return $ids;
    }

    /**
     * @param  array<int, array<string, mixed>>  $bills
     * @param  array<int, int>  $ids
     */
    private function writeLines(array $bills, array $ids): void
    {
        $items = $payments = [];
        foreach ($bills as $i => $b) {
            foreach ($b['items'] as $line) {
                $items[] = [
                    'tenant_id' => $this->tenantId, 'bill_id' => $ids[$i], 'client_uuid' => $line['client_uuid'],
                    'item_id' => $line['item_id'], 'variant_id' => $line['variant_id'] ?? null, 'name_snapshot' => $line['name'],
                    'qty' => BillTotals::qty($line['qty']), 'unit_price' => self::money($line['unit_price']),
                    'discount' => self::money($line['discount'] ?? 0), 'tax_rate' => self::money($line['tax_rate'] ?? 0),
                    'tax_amount' => self::money($line['tax_amount'] ?? 0), 'line_total' => self::money($line['line_total']),
                    'kot_no' => $line['kot_no'] ?? null, 'note' => $line['note'] ?? null, 'business_date' => $b['business_date'],
                    'created_at' => $this->now,
                ];
            }
            foreach ($b['payments'] ?? [] as $p) {
                $payments[] = [
                    'tenant_id' => $this->tenantId, 'bill_id' => $ids[$i], 'client_uuid' => $p['client_uuid'], 'mode' => $p['mode'],
                    'amount' => self::money($p['amount']), 'reference' => $p['reference'] ?? null,
                    'business_date' => $b['business_date'], 'created_at' => $this->now,
                ];
            }
        }

        foreach (array_chunk($items, 500) as $chunk) {
            DB::table('bill_items')->insert($chunk);
        }
        foreach (array_chunk($payments, 500) as $chunk) {
            DB::table('bill_payments')->insert($chunk);
        }

        $addons = [];
        foreach ($bills as $b) {
            foreach ($b['items'] as $line) {
                foreach ($line['addons'] ?? [] as $a) {
                    $addons[] = ['uuid' => $line['client_uuid'], 'addon_id' => $a['addon_id'], 'name_snapshot' => $a['name'], 'price' => self::money($a['price'])];
                }
            }
        }
        if ($addons) {
            $lineIds = DB::table('bill_items')->where('tenant_id', $this->tenantId)->whereIn('client_uuid', array_unique(array_column($addons, 'uuid')))->pluck('id', 'client_uuid');
            $rows = array_map(fn ($a) => ['tenant_id' => $this->tenantId, 'bill_item_id' => $lineIds[$a['uuid']]] + Arr::except($a, ['uuid']), $addons);
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('bill_item_addons')->insert($chunk);
            }
        }
    }

    /**
     * Tab bills put a charge on the customer's ledger; the cached balance is recomputed from the ledger.
     *
     * @param  array<int, array<string, mixed>>  $bills
     * @param  array<int, int>  $ids
     */
    private function chargeTabs(array $bills, array $ids): void
    {
        $rows = [];
        foreach ($bills as $i => $b) {
            $tabPayments = array_filter($b['payments'] ?? [], fn ($p) => $p['mode'] === 'tab');
            $tab = Money::zero()->add(...array_map(fn ($p) => BillTotals::m($p['amount']), $tabPayments));
            if ($tab->isZero() || ! in_array($b['status'], ['paid', 'tab'], true)
                || DB::table('customer_ledger')->where('bill_id', $ids[$i])->where('type', 'charge')->exists()) {
                continue;
            }
            $rows[] = [
                'tenant_id' => $this->tenantId, 'customer_id' => $b['customer_id'], 'bill_id' => $ids[$i], 'type' => 'charge',
                'amount' => $tab->toDecimal(), 'reference' => $b['bill_no'], 'entry_date' => $b['business_date'],
                'created_at' => $this->now, 'updated_at' => $this->now,
            ];
            $this->log('tab.charged', 'bills', $ids[$i], ['bill_no' => $b['bill_no'], 'amount' => $tab->toDecimal()], $b['user_id'], $b['billed_at']);
        }

        if ($rows) {
            DB::table('customer_ledger')->insert($rows);
            $this->refreshBalances(array_column($rows, 'customer_id'));
        }
    }

    /** @param array<int, array<string, mixed>> $bills newly inserted bills only */
    private function countVisits(array $bills): void
    {
        $byCustomer = [];
        foreach ($bills as $b) {
            if (! empty($b['customer_id']) && in_array($b['status'], ['paid', 'tab'], true)) {
                $at = self::ts($b['billed_at']);
                $byCustomer[$b['customer_id']] ??= ['n' => 0, 'last' => $at];
                $byCustomer[$b['customer_id']]['n']++;
                $byCustomer[$b['customer_id']]['last'] = max($byCustomer[$b['customer_id']]['last'], $at);
            }
        }

        foreach ($byCustomer as $id => $v) {
            DB::table('customers')->where('id', $id)->where('tenant_id', $this->tenantId)->update([
                'visit_count' => DB::raw('visit_count + '.(int) $v['n']),
                'last_visit_at' => DB::raw('GREATEST(COALESCE(last_visit_at, \'1970-01-01\'), '.DB::getPdo()->quote($v['last']).')'),
                'updated_at' => $this->now,
            ]);
        }
    }

    // ---------------------------------------------------------------- bill events

    /**
     * @param  array<int, mixed>  $events
     * @return array<int, array<string, mixed>>
     */
    private function events(array $events): array
    {
        $results = [];
        $valid = [];
        foreach ($events as $i => $e) {
            $v = Validator::make(is_array($e) ? $e : [], [
                'client_uuid' => ['required', 'uuid'], 'bill_client_uuid' => ['required', 'uuid'], 'user_id' => ['required', 'integer'],
                'action' => ['required', 'in:item_removed,cancelled,deleted_after_print,discount,price_override,reprint,refund,payment_changed'],
                'amount' => ['nullable', 'numeric', 'between:-9999999999,9999999999'], 'reason' => ['nullable', 'string', 'max:255'],
                'meta' => ['nullable', 'array'], 'occurred_at' => ['required', 'date'], 'business_date' => ['required', 'date_format:Y-m-d'],
            ]);
            if ($v->fails()) {
                $results[$i] = $this->reject('bill_events', $e['client_uuid'] ?? null, $v->errors()->toArray());
            } else {
                $valid[$i] = $v->validated();
            }
        }

        if ($valid !== []) {
            $users = DB::table('users')->where('tenant_id', $this->tenantId)->whereIn('id', array_column($valid, 'user_id'))->pluck('id')->flip();
            DB::transaction(function () use (&$results, $valid, $users) {
                $this->storeEvents($results, $valid, $users);
            }, 3);
        }

        ksort($results);

        return array_values($results);
    }

    /**
     * @param  array<int, array<string, mixed>>  $results
     * @param  array<int, array<string, mixed>>  $valid
     * @param  Collection<int|string, int>  $users
     */
    private function storeEvents(array &$results, array $valid, Collection $users): void
    {
        $existing = BillEvent::whereIn('client_uuid', array_column($valid, 'client_uuid'))->lockForUpdate()->pluck('id', 'client_uuid')->all();
        $bills = Bill::whereIn('client_uuid', array_column($valid, 'bill_client_uuid'))->pluck('id', 'client_uuid');
        $rows = [];

        foreach ($valid as $i => $e) {
            if (array_key_exists($e['client_uuid'], $existing)) {
                $results[$i] = ['client_uuid' => $e['client_uuid'], 'id' => $existing[$e['client_uuid']], 'status' => 'duplicate'];

                continue;
            }
            if (! isset($users[$e['user_id']])) {
                $results[$i] = $this->reject('bill_events', $e['client_uuid'], ['user_id' => ['Unknown staff member.']]);

                continue;
            }
            $existing[$e['client_uuid']] = null;   // guards against the same event twice in one batch
            $rows[$i] = [
                'tenant_id' => $this->tenantId, 'outlet_id' => $this->device->outlet_id, 'client_uuid' => $e['client_uuid'],
                'bill_id' => $bills[$e['bill_client_uuid']] ?? null, 'bill_client_uuid' => $e['bill_client_uuid'],
                'user_id' => $e['user_id'], 'action' => $e['action'], 'amount' => isset($e['amount']) ? self::money($e['amount']) : null,
                'reason' => $e['reason'] ?? null, 'meta' => isset($e['meta']) ? json_encode($e['meta']) : null,
                'occurred_at' => self::ts($e['occurred_at']), 'business_date' => $e['business_date'], 'created_at' => $this->now,
            ];
            $this->dates[$e['business_date']] = true;
        }

        if ($rows === []) {
            return;
        }

        DB::table('bill_events')->insert(array_values($rows));
        $ids = BillEvent::whereIn('client_uuid', array_column($rows, 'client_uuid'))->pluck('id', 'client_uuid');
        foreach ($rows as $i => $r) {
            $id = (int) $ids[$r['client_uuid']];
            $results[$i] = ['client_uuid' => $r['client_uuid'], 'id' => $id, 'status' => 'created'];
            $this->newEventIds[] = $id;
            $this->logEvent($r, $id);
        }
        $this->applyEventEffects(array_column($rows, 'bill_client_uuid'));
    }

    /**
     * Cancel / delete-after-print -> cancelled; full refund -> refunded; tab charges reversed.
     * Runs whichever arrives first, the event or the bill.
     *
     * @param  array<int, string>  $billUuids
     */
    private function applyEventEffects(array $billUuids): void
    {
        if ($billUuids === []) {
            return;
        }

        // One query in the common case (no events for these bills); link orphans only when there are some.
        $events = BillEvent::whereIn('bill_client_uuid', $billUuids)->get(['id', 'bill_id', 'bill_client_uuid', 'action', 'amount', 'occurred_at', 'business_date']);
        if ($events->isEmpty()) {
            return;
        }

        $orphans = $events->whereNull('bill_id');
        if ($orphans->isNotEmpty()) {
            $billIds = Bill::whereIn('client_uuid', $orphans->pluck('bill_client_uuid')->unique()->values())->pluck('id', 'client_uuid');
            foreach ($billIds as $uuid => $id) {
                DB::table('bill_events')->where('tenant_id', $this->tenantId)->where('bill_client_uuid', $uuid)->whereNull('bill_id')->update(['bill_id' => $id]);
                $orphans->where('bill_client_uuid', $uuid)->each(fn (BillEvent $e) => $e->setAttribute('bill_id', $id));
            }
        }

        $events = $events->whereIn('action', [BillEventAction::Cancelled, BillEventAction::DeletedAfterPrint, BillEventAction::Refund])
            ->whereNotNull('bill_id')->sortBy('occurred_at')->values();
        if ($events->isEmpty()) {
            return;
        }

        $bills = Bill::whereIn('id', $events->pluck('bill_id'))->get()->keyBy('id');
        $customers = [];
        foreach ($events as $e) {
            $bill = $bills[$e->bill_id];
            $isRefund = $e->action->value === 'refund';
            $full = ! $isRefund || $e->amount === null || BillTotals::m($e->amount)->paise() >= BillTotals::m($bill->total)->paise();

            if (! $full || in_array($bill->status->value, ['cancelled', 'refunded'], true)) {
                continue;
            }

            $to = $isRefund ? 'refunded' : 'cancelled';
            $bill->forceFill(['status' => $to])->save();
            $this->dates[$bill->business_date->toDateString()] = true;

            $charge = (string) DB::table('customer_ledger')->where('bill_id', $bill->id)->where('type', 'charge')->sum('amount');
            $reversed = DB::table('customer_ledger')->where('bill_id', $bill->id)->where('type', 'adjustment')->exists();
            if (BillTotals::m($charge)->paise() > 0 && ! $reversed && $bill->customer_id) {
                DB::table('customer_ledger')->insert([
                    'tenant_id' => $this->tenantId, 'customer_id' => $bill->customer_id, 'bill_id' => $bill->id, 'type' => 'adjustment',
                    'amount' => BillTotals::m($charge)->negate()->toDecimal(), 'reference' => "{$to}:{$bill->bill_no}",
                    'entry_date' => $e->business_date->toDateString(), 'created_at' => $this->now, 'updated_at' => $this->now,
                ]);
                $customers[] = $bill->customer_id;
            }
        }

        $this->refreshBalances($customers);
    }

    // ---------------------------------------------------------------- expenses & cash days

    /**
     * @param  array<int, mixed>  $expenses
     * @return array<int, array<string, mixed>>
     */
    private function expenses(array $expenses): array
    {
        $results = [];
        foreach ($expenses as $x) {
            $v = Validator::make(is_array($x) ? $x : [], [
                'client_uuid' => ['required', 'uuid'],
                'user_id' => ['required', 'integer', 'exists:users,id,tenant_id,'.$this->tenantId],
                'category_id' => ['required', 'integer', function (string $attr, mixed $value, \Closure $fail) {
                    $ok = DB::table('expense_categories')->where('id', $value)
                        ->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $this->tenantId))->exists();
                    $ok || $fail('Unknown expense category.');
                }],
                'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id,tenant_id,'.$this->tenantId],
                'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
                'mode' => ['sometimes', 'in:cash,upi,card,bank,credit'], 'note' => ['nullable', 'string', 'max:255'],
                'source' => ['sometimes', 'in:manual,voice,photo'], 'gst_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
                'business_date' => ['required', 'date_format:Y-m-d'], 'deleted' => ['sometimes', 'boolean'],
            ]);
            if ($v->fails()) {
                $results[] = $this->reject('expenses', $x['client_uuid'] ?? null, $v->errors()->toArray());

                continue;
            }
            $d = $v->validated();
            $results[] = DB::transaction(fn () => $this->storeExpense($d), 3);
        }

        return $results;
    }

    /**
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    private function storeExpense(array $d): array
    {
        $expense = Expense::withTrashed()->where('client_uuid', $d['client_uuid'])->lockForUpdate()->first()
            ?? new Expense(['client_uuid' => $d['client_uuid'], 'tenant_id' => $this->tenantId, 'outlet_id' => $this->device->outlet_id]);
        $isNew = ! $expense->exists;
        $before = $expense->getAttributes();

        $expense->fill(Arr::except($d, ['deleted', 'client_uuid', 'amount', 'gst_amount']) + ['mode' => 'cash', 'source' => 'manual']);
        $expense->setAttribute('amount', self::money($d['amount']));
        array_key_exists('gst_amount', $d) && $expense->setAttribute('gst_amount', $d['gst_amount'] === null ? null : self::money($d['gst_amount']));

        $deleting = ($d['deleted'] ?? false) && $expense->deleted_at === null;
        $changed = $expense->isDirty();
        $changed && $expense->save();
        $deleting && $expense->delete();

        if ($isNew || $changed || $deleting) {
            $this->dates[$d['business_date']] = true;
            isset($before['business_date']) && $this->dates[Carbon::parse($before['business_date'])->toDateString()] = true;
            $keys = ['amount', 'category_id', 'mode', 'business_date'];
            $this->log(
                $deleting ? 'expense.deleted' : ($isNew ? 'expense.created' : 'expense.updated'),
                'expenses', $expense->id,
                $isNew ? ['amount' => $expense->amount, 'category_id' => $expense->category_id, 'mode' => $expense->mode->value, 'source' => $expense->source->value]
                    : ['before' => Arr::only($before, $keys), 'after' => Arr::only($expense->getAttributes(), $keys)],
                (int) $d['user_id'], null,
            );
        }

        return ['client_uuid' => $d['client_uuid'], 'id' => $expense->id, 'status' => $isNew ? 'created' : (($changed || $deleting) ? 'updated' : 'duplicate')];
    }

    /**
     * Opening/counted cash come from the phone; cash sales, cash expenses, expected and difference are
     * computed server-side by UpdateDailySummaries.
     *
     * @param  array<int, mixed>  $days
     * @return array<int, array<string, mixed>>
     */
    private function cashDays(array $days): array
    {
        $results = [];
        foreach ($days as $x) {
            $v = Validator::make(is_array($x) ? $x : [], [
                'client_uuid' => ['required', 'uuid'], 'business_date' => ['required', 'date_format:Y-m-d'],
                'opening_cash' => ['sometimes', 'numeric', 'min:0', 'max:9999999999'],
                'counted_cash' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
                'closed_by' => ['nullable', 'integer', 'exists:users,id,tenant_id,'.$this->tenantId], 'closed_at' => ['nullable', 'date'],
            ]);
            if ($v->fails()) {
                $results[] = $this->reject('cash_days', $x['client_uuid'] ?? null, $v->errors()->toArray());

                continue;
            }
            $d = $v->validated();
            $results[] = DB::transaction(fn () => $this->storeCashDay($d), 3);
        }

        return $results;
    }

    /**
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    private function storeCashDay(array $d): array
    {
        $day = CashDay::where('outlet_id', $this->device->outlet_id)->where('business_date', $d['business_date'])->lockForUpdate()->first()
            ?? CashDay::where('client_uuid', $d['client_uuid'])->lockForUpdate()->first()
            ?? new CashDay(['client_uuid' => $d['client_uuid'], 'tenant_id' => $this->tenantId, 'outlet_id' => $this->device->outlet_id, 'business_date' => $d['business_date']]);
        $isNew = ! $day->exists;

        if (! $isNew && $day->business_date->toDateString() !== $d['business_date']) {
            return $this->reject('cash_days', $d['client_uuid'], ['business_date' => ['This cash day already exists for another date.']]);
        }

        foreach (['opening_cash', 'counted_cash'] as $f) {
            array_key_exists($f, $d) && $day->setAttribute($f, $d[$f] === null ? null : self::money($d[$f]));
        }
        array_key_exists('closed_by', $d) && $day->setAttribute('closed_by', $d['closed_by']);
        array_key_exists('closed_at', $d) && $day->setAttribute('closed_at', $d['closed_at'] ? self::ts($d['closed_at']) : null);

        $changed = $day->isDirty();
        $changed && $day->save();
        $this->dates[$d['business_date']] = true;

        return ['client_uuid' => $d['client_uuid'], 'id' => $day->id, 'status' => $isNew ? 'created' : ($changed ? 'updated' : 'duplicate')];
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Ids the batch refers to, one query per table. Soft-deleted rows count: a bill may name a since-deleted item.
     *
     * @param  array<int, array<string, mixed>>  $bills
     * @return array<string, mixed>
     */
    private function loadRefs(array $bills): array
    {
        $ids = function (string $table, array $ids): array {
            $ids = array_values(array_unique(array_filter($ids)));

            return $ids ? DB::table($table)->where('tenant_id', $this->tenantId)->whereIn('id', $ids)->pluck('id')->flip()->all() : [];
        };
        $lines = array_merge([], ...array_map(fn ($b) => $b['items'], array_values($bills)));
        $addons = array_merge([], ...array_map(fn ($l) => $l['addons'] ?? [], $lines));
        $payments = array_merge([], ...array_map(fn ($b) => $b['payments'] ?? [], array_values($bills)));
        $customerIds = array_values(array_filter(array_column($bills, 'customer_id')));
        $owners = fn (string $table, array $uuids) => $uuids
            ? DB::table($table)->join('bills', 'bills.id', '=', "{$table}.bill_id")->where("{$table}.tenant_id", $this->tenantId)
                ->whereIn("{$table}.client_uuid", $uuids)
                ->selectRaw("{$table}.client_uuid as line_uuid, bills.client_uuid as bill_uuid")->pluck('bill_uuid', 'line_uuid')->all()
            : [];

        return [
            'users' => $ids('users', array_column($bills, 'user_id')),
            'tables' => $ids('dining_tables', array_column($bills, 'table_id')),
            'items' => $ids('items', array_column($lines, 'item_id')),
            'variants' => $ids('item_variants', array_column($lines, 'variant_id')),
            'addons' => $ids('addons', array_column($addons, 'addon_id')),
            'customers' => $customerIds ? DB::table('customers')->where('tenant_id', $this->tenantId)->whereIn('id', $customerIds)->pluck('tab_enabled', 'id')->all() : [],
            'line_owner' => $owners('bill_items', array_column($lines, 'client_uuid')),
            'payment_owner' => $owners('bill_payments', array_column($payments, 'client_uuid')),
        ];
    }

    /**
     * @param  array<string, mixed>  $b
     * @param  array<string, mixed>  $refs
     * @param  Collection<string, string>  $takenNos  bill_no => client_uuid already stored
     * @param  array<string, true>  $seen
     * @return array<string, array<int, string>>|null
     */
    private function billProblem(array $b, array $refs, Collection $takenNos, array $seen): ?array
    {
        $bad = [];
        $add = function (string $key, string $msg) use (&$bad) {
            $bad[$key][] = $msg;
        };

        isset($seen[$b['client_uuid']]) && $add('client_uuid', 'Sent twice in this batch.');
        if (isset($seen['no:'.$b['bill_no']]) || ($takenNos[$b['bill_no']] ?? $b['client_uuid']) !== $b['client_uuid']) {
            $add('bill_no', 'Bill number already used by another bill.');
        }
        isset($refs['users'][$b['user_id']]) || $add('user_id', 'Unknown staff member.');
        empty($b['table_id']) || isset($refs['tables'][$b['table_id']]) || $add('table_id', 'Unknown table.');
        empty($b['customer_id']) || array_key_exists($b['customer_id'], $refs['customers']) || $add('customer_id', 'Unknown customer.');

        foreach ($b['items'] as $i => $line) {
            isset($refs['items'][$line['item_id']]) || $add("items.{$i}.item_id", 'Unknown item.');
            empty($line['variant_id']) || isset($refs['variants'][$line['variant_id']]) || $add("items.{$i}.variant_id", 'Unknown variant.');
            foreach ($line['addons'] ?? [] as $j => $a) {
                isset($refs['addons'][$a['addon_id']]) || $add("items.{$i}.addons.{$j}.addon_id", 'Unknown add-on.');
            }
            // A line id already stored under a different bill must not be reused.
            $owner = $refs['line_owner'][$line['client_uuid']] ?? $b['client_uuid'];
            $owner === $b['client_uuid'] || $add("items.{$i}.client_uuid", 'Line id belongs to another bill.');
        }
        foreach ($b['payments'] ?? [] as $i => $p) {
            $owner = $refs['payment_owner'][$p['client_uuid']] ?? $b['client_uuid'];
            $owner === $b['client_uuid'] || $add("payments.{$i}.client_uuid", 'Payment id belongs to another bill.');
        }

        $hasTab = array_filter($b['payments'] ?? [], fn ($p) => $p['mode'] === 'tab') !== [];
        if ($hasTab && (empty($b['customer_id']) || ! ($refs['customers'][$b['customer_id']] ?? false))) {
            $add('payments', 'Tab payments need a tab-enabled customer.');
        }

        return $bad ?: null;
    }

    /**
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    private function billRow(array $b): array
    {
        return [
            'tenant_id' => $this->tenantId, 'outlet_id' => $this->device->outlet_id, 'client_uuid' => $b['client_uuid'],
            'device_id' => $this->device->id, 'user_id' => $b['user_id'], 'bill_no' => $b['bill_no'], 'order_type' => $b['order_type'],
            'table_id' => $b['table_id'] ?? null, 'customer_id' => $b['customer_id'] ?? null, 'status' => $b['status'],
            'subtotal' => self::money($b['subtotal']), 'discount' => self::money($b['discount'] ?? 0),
            'discount_reason' => $b['discount_reason'] ?? null, 'tax_total' => self::money($b['tax_total'] ?? 0),
            'cgst' => self::money($b['cgst'] ?? 0), 'sgst' => self::money($b['sgst'] ?? 0), 'igst' => self::money($b['igst'] ?? 0),
            'round_off' => self::money($b['round_off'] ?? 0), 'total' => self::money($b['total']),
            'is_gst_bill' => (bool) ($b['is_gst_bill'] ?? false), 'print_count' => $b['print_count'] ?? 0,
            'billed_at' => self::ts($b['billed_at']), 'business_date' => $b['business_date'],
            'synced_at' => $this->now, 'created_at' => $this->now, 'updated_at' => $this->now,
        ];
    }

    /** @param array<int, int|string> $customerIds */
    private function refreshBalances(array $customerIds): void
    {
        foreach (array_unique($customerIds) as $id) {
            $balance = (string) DB::table('customer_ledger')->where('tenant_id', $this->tenantId)->where('customer_id', $id)->sum('amount');
            DB::table('customers')->where('id', $id)->where('tenant_id', $this->tenantId)
                ->update(['tab_balance' => BillTotals::m($balance)->toDecimal(), 'updated_at' => $this->now]);
            $limit = DB::table('customers')->where('id', $id)->value('credit_limit');
            if ($limit !== null && (float) $limit > 0 && BillTotals::m($balance)->paise() > BillTotals::m((string) $limit)->paise()) {
                $this->log('tab.limit_exceeded', 'customers', (int) $id, ['balance' => BillTotals::m($balance)->toDecimal(), 'credit_limit' => (string) $limit], null, null);
            }
        }
    }

    /** @param array<string, mixed> $row */
    private function logEvent(array $row, int $id): void
    {
        $event = match ($row['action']) {
            'cancelled', 'deleted_after_print' => 'bill.cancelled',
            'refund' => 'bill.refunded',
            'reprint' => 'bill.reprinted',
            'payment_changed' => 'bill.payment_changed',
            'price_override' => 'bill.price_overridden',
            default => null,
        };
        if ($event === null) {
            return;
        }

        $meta = $row['meta'] ? (array) json_decode($row['meta'], true) : [];
        $data = ['bill_client_uuid' => $row['bill_client_uuid'], 'reason' => $row['reason'], 'amount' => $row['amount']]
            + Arr::only($meta, ['from', 'to', 'item', 'list_price', 'charged', 'count']);

        $this->log($event, 'bill_events', $id, array_filter($data, fn ($v) => $v !== null), (int) $row['user_id'], $row['occurred_at']);
    }

    /** @param array<string, mixed> $data */
    private function log(string $event, string $entity, int $id, array $data, ?int $userId, ?string $occurredAt): void
    {
        $this->logs[] = [
            'tenant_id' => $this->tenantId, 'outlet_id' => $this->device->outlet_id, 'actor_type' => $userId ? 'user' : 'device',
            'actor_id' => $userId ?: $this->device->id, 'event' => $event, 'entity' => $entity, 'entity_id' => $id,
            'data' => json_encode($data), 'device_id' => $this->device->id,
            'occurred_at' => $occurredAt ? self::ts($occurredAt) : null, 'created_at' => $this->now,
        ];
    }

    private function flushLogs(?string $appVersion, ?string $ip): void
    {
        foreach (array_chunk($this->logs, 500) as $chunk) {
            DB::table('activity_logs')->insert(array_map(fn ($r) => $r + ['ip' => $ip, 'app_version' => $appVersion], $chunk));
        }
    }

    /**
     * @param  array<string, mixed>  $errors
     * @return array<string, mixed>
     */
    private function reject(string $entity, mixed $uuid, array $errors): array
    {
        $uuid = is_string($uuid) ? $uuid : null;
        $this->errors[] = ['entity' => $entity, 'client_uuid' => $uuid, 'type' => 'rejected', 'errors' => $errors];

        return ['client_uuid' => $uuid, 'status' => 'rejected', 'errors' => $errors];
    }

    private function dispatchJobs(): void
    {
        $dates = array_keys($this->dates);
        $t = $this->tenantId;
        $o = $this->device->outlet_id;

        if ($dates) {
            UpdateDailySummaries::dispatch($t, $o, $dates);
            UpdateItemDailySales::dispatch($t, $o, $dates);
        }
        $this->newEventIds && EvaluateLeakageRules::dispatch($t, $this->newEventIds);
        $this->loyaltyBills && app(LoyaltyService::class)->earnForBills($t, $this->loyaltyBills);
        $this->stockBills && DeductStock::dispatch($t, $o, array_values(array_unique($this->stockBills)));
    }

    private static function money(mixed $v): string
    {
        return BillTotals::m($v)->toDecimal();
    }

    /** Device timestamps are stored in UTC. */
    private static function ts(string $v): string
    {
        return Carbon::parse($v)->utc()->format('Y-m-d H:i:s');
    }
}
