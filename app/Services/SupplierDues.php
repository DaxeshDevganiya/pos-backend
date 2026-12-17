<?php

namespace App\Services;

use App\Enums\SupplierBillStatus;
use App\Models\Expense;
use App\Models\SupplierBill;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** Supplier balances: balance_due = Σ (bill amount − paid). Payments are applied to bills oldest-due first. */
class SupplierDues
{
    /** A credit expense with a supplier becomes an unpaid supplier bill (once). */
    public function fromExpense(Expense $expense): ?SupplierBill
    {
        if ($expense->mode->value !== 'credit' || ! $expense->supplier_id) {
            return null;
        }

        $ref = "expense:{$expense->id}";
        $bill = SupplierBill::withoutGlobalScopes()->where('tenant_id', $expense->tenant_id)->where('bill_ref', $ref)->first();
        if ($bill) {
            return $bill;
        }

        $bill = SupplierBill::withoutGlobalScopes()->create([
            'tenant_id' => $expense->tenant_id, 'outlet_id' => $expense->outlet_id, 'supplier_id' => $expense->supplier_id,
            'bill_ref' => $ref, 'bill_date' => $expense->business_date, 'amount' => $expense->amount,
            'gst_amount' => $expense->gst_amount ?? 0, 'status' => SupplierBillStatus::Unpaid,
        ]);
        $this->refresh($expense->tenant_id, $expense->supplier_id);

        return $bill;
    }

    /**
     * Applies a payment to one bill, or across open bills oldest-due first. Returns the unapplied remainder.
     */
    public function apply(int $tenantId, int $supplierId, string $amount, ?int $billId = null): Money
    {
        $left = Money::from($amount);
        $bills = SupplierBill::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('supplier_id', $supplierId)
            ->where('status', '!=', SupplierBillStatus::Paid)
            ->when($billId, fn ($q) => $q->whereKey($billId))
            ->orderByRaw('due_date is null')->orderBy('due_date')->orderBy('bill_date')->orderBy('id')->lockForUpdate()->get();

        foreach ($bills as $bill) {
            if ($left->isZero() || $left->isNegative()) {
                break;
            }
            $open = Money::from($bill->amount)->sub(Money::from($bill->paid_amount));
            $pay = $left->paise() >= $open->paise() ? $open : $left;
            $paid = Money::from($bill->paid_amount)->add($pay);
            $bill->update([
                'paid_amount' => $paid->toDecimal(),
                'status' => $paid->paise() >= Money::from($bill->amount)->paise() ? SupplierBillStatus::Paid : SupplierBillStatus::Partial,
            ]);
            $left = $left->sub($pay);
        }

        $this->refresh($tenantId, $supplierId);

        return $left;
    }

    public function refresh(int $tenantId, int $supplierId): void
    {
        $due = (string) DB::table('supplier_bills')->where('tenant_id', $tenantId)->where('supplier_id', $supplierId)
            ->selectRaw('coalesce(sum(amount - paid_amount), 0) d')->value('d');
        DB::table('suppliers')->where('id', $supplierId)->where('tenant_id', $tenantId)
            ->update(['balance_due' => Money::from($due)->toDecimal(), 'updated_at' => now()]);
    }
}
