<?php

namespace App\Services\Sync;

use App\Support\Money;

/**
 * Recomputes a pushed bill's arithmetic. The phone is the owner of truth (the receipt is already printed),
 * so mismatches never change what is stored; they are reported and logged to sync_logs.errors.
 */
final class BillTotals
{
    /**
     * @param  array<string, mixed>  $bill  validated bill payload
     * @return array<int, array{field: string, sent: string, computed: string}>
     */
    public static function check(array $bill): array
    {
        $issues = [];
        $flag = function (string $field, Money $sent, Money $computed, int $tolerance = 0) use (&$issues) {
            if (abs($sent->paise() - $computed->paise()) > $tolerance) {
                $issues[] = ['field' => $field, 'sent' => $sent->toDecimal(), 'computed' => $computed->toDecimal()];
            }
        };

        $subtotal = Money::zero();
        $itemTax = Money::zero();
        foreach ($bill['items'] as $i => $line) {
            $expected = self::m($line['unit_price'])->times(self::qty($line['qty']))->sub(self::m($line['discount'] ?? 0));
            $flag("items.{$i}.line_total", self::m($line['line_total']), $expected);
            $subtotal = $subtotal->add(self::m($line['line_total']));
            $itemTax = $itemTax->add(self::m($line['tax_amount'] ?? 0));
        }

        $tax = self::m($bill['tax_total'] ?? 0);
        $flag('subtotal', self::m($bill['subtotal']), $subtotal);
        $flag('tax_total', $tax, self::m($bill['cgst'] ?? 0)->add(self::m($bill['sgst'] ?? 0), self::m($bill['igst'] ?? 0)));
        // Per-line rounding may differ from bill-level rounding by up to a paisa a line.
        $flag('tax_total_vs_items', $tax, $itemTax, count($bill['items']));

        $base = self::m($bill['subtotal'])->sub(self::m($bill['discount'] ?? 0))->add(self::m($bill['round_off'] ?? 0));
        $total = self::m($bill['total']);
        // Prices may be tax-exclusive (tax added on top) or tax-inclusive (already in the line prices).
        if (! $total->equals($base->add($tax)) && ! $total->equals($base)) {
            $flag('total', $total, $base->add($tax));
        }

        if (in_array($bill['status'], ['paid', 'tab'], true) && ! empty($bill['payments'])) {
            $paid = Money::zero()->add(...array_map(fn ($p) => self::m($p['amount']), $bill['payments']));
            $flag('payments', $paid, $total);
        }

        return $issues;
    }

    /** Quantity as a plain decimal string with up to 3 places: 2 -> "2", 1.5 -> "1.5". */
    public static function qty(mixed $qty): string
    {
        $s = rtrim(rtrim(number_format((float) $qty, 3, '.', ''), '0'), '.');

        return $s === '' ? '0' : $s;
    }

    public static function m(mixed $v): Money
    {
        return Money::from(is_int($v) || is_float($v) ? $v : (string) $v);
    }
}
