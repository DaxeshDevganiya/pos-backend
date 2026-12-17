<?php

namespace App\Services;

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Support\TenantClock;
use Illuminate\Support\Facades\DB;

/**
 * Every stock change goes through move(): one stock_movements row and the matching outlet_stock update,
 * then a low-stock check. Quantities are signed: + in, − out.
 */
class StockService
{
    public function __construct(private readonly AlertService $alerts, private readonly ActivityLogger $activity) {}

    public function move(int $tenantId, int $outletId, int $ingredientId, string $type, float $qty, ?string $refType = null, ?int $refId = null, ?string $businessDate = null): void
    {
        $qty = round($qty, 3);
        if ($qty == 0.0) {
            return;
        }

        $now = now();
        DB::table('stock_movements')->insert([
            'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'ingredient_id' => $ingredientId, 'type' => $type, 'qty' => $qty,
            'ref_type' => $refType, 'ref_id' => $refId, 'business_date' => $businessDate ?? TenantClock::today($tenantId), 'created_at' => $now,
        ]);
        DB::table('outlet_stock')->upsert(
            [['tenant_id' => $tenantId, 'outlet_id' => $outletId, 'ingredient_id' => $ingredientId, 'qty_on_hand' => $qty, 'updated_at' => $now]],
            ['tenant_id', 'outlet_id', 'ingredient_id'],
            ['qty_on_hand' => DB::raw('qty_on_hand + ('.$qty.')'), 'updated_at' => $now],
        );

        $this->checkLow($tenantId, $outletId, $ingredientId);
    }

    public function onHand(int $tenantId, int $outletId, int $ingredientId): float
    {
        return (float) DB::table('outlet_stock')->where('tenant_id', $tenantId)->where('outlet_id', $outletId)
            ->where('ingredient_id', $ingredientId)->value('qty_on_hand');
    }

    /** Below reorder level -> stock.low + low_stock alert (once per ingredient per day). */
    public function checkLow(int $tenantId, int $outletId, int $ingredientId): void
    {
        $ing = DB::table('ingredients')->where('id', $ingredientId)->where('tenant_id', $tenantId)->first(['id', 'name', 'unit', 'reorder_level', 'supplier_id']);
        if (! $ing || $ing->reorder_level === null) {
            return;
        }

        $qty = $this->onHand($tenantId, $outletId, $ingredientId);
        if ($qty >= (float) $ing->reorder_level) {
            return;
        }

        $alert = $this->alerts->raise($tenantId, AlertType::LowStock, "{$ing->name} is low: {$qty} {$ing->unit} left (reorder at {$ing->reorder_level}).",
            AlertSeverity::Warning, ['ingredient_id' => $ing->id, 'qty' => $qty, 'level' => (float) $ing->reorder_level, 'supplier_id' => $ing->supplier_id],
            'ingredient', $ing->id, $outletId);

        if ($alert->wasRecentlyCreated) {
            $this->activity->log('stock.low', ['ingredient' => $ing->name, 'qty' => $qty, 'level' => (float) $ing->reorder_level], null, [
                'tenant_id' => $tenantId, 'outlet_id' => $outletId, 'actor' => null,
            ]);
        }
    }
}
