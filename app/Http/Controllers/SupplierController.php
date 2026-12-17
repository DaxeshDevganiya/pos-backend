<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Http\Controllers\Menu\MenuResourceController;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierPayment;
use App\Services\SupplierDues;
use App\Support\Money;
use App\Support\TenantClock;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Suppliers and dues (Pro, feature supplier_dues). */
class SupplierController extends MenuResourceController
{
    protected string $model = Supplier::class;

    protected string $entity = 'supplier';

    protected ?string $eventPrefix = 'supplier';

    protected function rules(Request $request, ?Model $model): array
    {
        return [
            'name' => [$model ? 'sometimes' : 'required', 'string', 'max:150'],
            'phone' => ['nullable', 'regex:/^\d{10}$/'],
            'gstin' => ['nullable', 'string', 'size:15'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ];
    }

    protected function guardDelete(Model $model): void
    {
        if (Money::from((string) $model->getAttribute('balance_due'))->paise() > 0) {
            throw new ApiException('supplier_has_dues', 'Settle this supplier\'s dues before deleting.', 409);
        }
    }

    public function bills(string $id): JsonResponse
    {
        $supplier = $this->find($id);

        return response()->json(['data' => SupplierBill::where('supplier_id', $supplier->getKey())->orderByDesc('bill_date')->orderByDesc('id')->limit(500)->get()]);
    }

    public function storeBill(Request $request, string $id): JsonResponse
    {
        $supplier = $this->find($id);
        $data = $request->validate([
            'bill_ref' => ['nullable', 'string', 'max:60'],
            'bill_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:bill_date'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999', 'decimal:0,2'],
            'gst_amount' => ['nullable', 'numeric', 'min:0', 'lte:amount', 'decimal:0,2'],
            'photo' => ['nullable', 'image', 'max:8192'],
        ]);
        $tenantId = (int) TenantContext::current();
        $terms = $supplier->getAttribute('payment_terms_days');

        $bill = DB::transaction(function () use ($request, $data, $supplier, $tenantId, $terms) {
            $bill = SupplierBill::create([
                'outlet_id' => $this->outletId($request), 'supplier_id' => $supplier->getKey(), 'bill_ref' => $data['bill_ref'] ?? null,
                'bill_date' => $data['bill_date'], 'amount' => Money::from((string) $data['amount'])->toDecimal(),
                'due_date' => $data['due_date'] ?? ($terms !== null ? Carbon::parse($data['bill_date'])->addDays($terms)->toDateString() : null),
                'gst_amount' => Money::from((string) ($data['gst_amount'] ?? 0))->toDecimal(),
                'photo_path' => $request->file('photo')?->store("supplier-bills/{$tenantId}", 'local'),
            ]);
            app(SupplierDues::class)->refresh($tenantId, (int) $supplier->getKey());

            return $bill;
        });

        $this->activity->log('supplier_bill.created', ['amount' => $bill->amount, 'due' => $bill->due_date?->toDateString()], $bill);

        return response()->json(['data' => $bill->refresh()], 201);
    }

    /** Record a payment; partial allowed; without supplier_bill_id it is applied oldest-due first. */
    public function storePayment(Request $request, string $id): JsonResponse
    {
        $supplier = $this->find($id);
        $tenantId = (int) TenantContext::current();
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999', 'decimal:0,2'],
            'mode' => ['required', Rule::in(['cash', 'upi', 'bank', 'other'])],
            'reference' => ['nullable', 'string', 'max:120'],
            'paid_on' => ['nullable', 'date_format:Y-m-d'],
            'supplier_bill_id' => ['nullable', 'integer', Rule::exists('supplier_bills', 'id')->where('tenant_id', $tenantId)->where('supplier_id', $supplier->getKey())],
        ]);
        $amount = Money::from((string) $data['amount']);

        if ($amount->paise() > Money::from((string) $supplier->getAttribute('balance_due'))->paise()) {
            throw new ApiException('overpayment', 'The payment is more than what is due.', 422, ['balance_due' => $supplier->getAttribute('balance_due')]);
        }

        $payment = DB::transaction(function () use ($data, $supplier, $tenantId, $amount) {
            $payment = SupplierPayment::create([
                'supplier_id' => $supplier->getKey(), 'supplier_bill_id' => $data['supplier_bill_id'] ?? null, 'amount' => $amount->toDecimal(),
                'mode' => $data['mode'], 'reference' => $data['reference'] ?? null, 'paid_on' => $data['paid_on'] ?? TenantClock::today($tenantId),
            ]);
            $left = app(SupplierDues::class)->apply($tenantId, (int) $supplier->getKey(), $amount->toDecimal(), $data['supplier_bill_id'] ?? null);
            if ($left->paise() > 0) {
                throw new ApiException('overpayment', 'The payment is more than what is due on that bill.', 422, ['unapplied' => $left->toDecimal()]);
            }

            return $payment;
        });

        $this->activity->log('supplier.payment_recorded', ['amount' => $payment->amount, 'mode' => $data['mode']], $supplier);

        return response()->json(['data' => ['payment' => $payment, 'balance_due' => $supplier->refresh()->getAttribute('balance_due')]], 201);
    }
}
