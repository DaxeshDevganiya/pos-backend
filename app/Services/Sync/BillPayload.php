<?php

namespace App\Services\Sync;

use DateTimeImmutable;
use Throwable;

/**
 * Hand-written validation for pushed bills. Laravel's wildcard validator costs ~20 ms per nested bill, which alone
 * would blow the 500 ms budget for a 50-bill batch; this does the same checks in well under 1 ms per bill.
 * Returns [clean payload (known keys only), errors keyed like Laravel's dot notation].
 */
final class BillPayload
{
    private const MONEY = 9999999999;

    /** @var array<string, array<int, string>> */
    private array $errors = [];

    /**
     * @return array{0: array<string, mixed>|null, 1: array<string, array<int, string>>}
     */
    public static function validate(mixed $input): array
    {
        $v = new self;
        $clean = is_array($input) ? $v->bill($input) : null;
        if (! is_array($input)) {
            $v->fail('bill', 'Must be an object.');
        }

        return $v->errors ? [null, $v->errors] : [$clean, []];
    }

    /**
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    private function bill(array $b): array
    {
        $out = [];
        $this->uuid($b, $out, 'client_uuid');
        $this->str($b, $out, 'bill_no', 30, true);
        $this->in($b, $out, 'order_type', ['dine_in', 'takeaway', 'parcel', 'qr_order']);
        $this->int($b, $out, 'table_id', false);
        $this->int($b, $out, 'customer_id', false);
        $this->int($b, $out, 'user_id', true);
        $this->in($b, $out, 'status', ['open', 'paid', 'tab', 'cancelled', 'refunded']);
        $this->num($b, $out, 'subtotal', true);
        foreach (['discount', 'tax_total', 'cgst', 'sgst', 'igst'] as $f) {
            $this->num($b, $out, $f, false);
        }
        $this->num($b, $out, 'round_off', false, -9999, 9999);
        $this->num($b, $out, 'total', true);
        $this->str($b, $out, 'discount_reason', 120, false);
        if (array_key_exists('is_gst_bill', $b)) {
            is_bool($b['is_gst_bill']) || in_array($b['is_gst_bill'], [0, 1, '0', '1'], true) ? $out['is_gst_bill'] = (bool) $b['is_gst_bill'] : $this->fail('is_gst_bill', 'Must be true or false.');
        }
        $this->int($b, $out, 'print_count', false, 0, 255);
        $this->date($b, $out, 'billed_at');
        $this->ymd($b, $out, 'business_date');

        $items = $b['items'] ?? null;
        if (! is_array($items) || ! array_is_list($items) || count($items) < 1 || count($items) > 200) {
            $this->fail('items', 'Between 1 and 200 lines are required.');
        } else {
            $seen = [];
            foreach ($items as $i => $line) {
                $out['items'][$i] = is_array($line) ? $this->line($line, "items.{$i}", $seen) : $this->fail("items.{$i}", 'Must be an object.');
            }
        }

        $payments = $b['payments'] ?? [];
        if (! is_array($payments) || ! array_is_list($payments) || count($payments) > 10) {
            $this->fail('payments', 'At most 10 payments.');
        } else {
            $seen = [];
            $out['payments'] = [];
            foreach ($payments as $i => $p) {
                $k = "payments.{$i}";
                if (! is_array($p)) {
                    $this->fail($k, 'Must be an object.');

                    continue;
                }
                $row = [];
                $this->uuid($p, $row, 'client_uuid', $k);
                $this->in($p, $row, 'mode', ['cash', 'upi', 'card', 'tab', 'other'], $k);
                $this->num($p, $row, 'amount', true, -self::MONEY, self::MONEY, $k);
                $this->str($p, $row, 'reference', 120, false, $k);
                if (isset($row['client_uuid'])) {
                    isset($seen[$row['client_uuid']]) && $this->fail("{$k}.client_uuid", 'Duplicate payment id.');
                    $seen[$row['client_uuid']] = true;
                }
                $out['payments'][$i] = $row;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $l
     * @param  array<array-key, true>  $seen
     * @return array<string, mixed>
     */
    private function line(array $l, string $k, array &$seen): array
    {
        $row = [];
        $this->uuid($l, $row, 'client_uuid', $k);
        if (isset($row['client_uuid'])) {
            isset($seen[$row['client_uuid']]) && $this->fail("{$k}.client_uuid", 'Duplicate line id.');
            $seen[$row['client_uuid']] = true;
        }
        $this->int($l, $row, 'item_id', true, 1, PHP_INT_MAX, $k);
        $this->int($l, $row, 'variant_id', false, 1, PHP_INT_MAX, $k);
        $this->str($l, $row, 'name', 150, true, $k);
        $this->num($l, $row, 'qty', true, 0.001, 99999, $k);
        $this->num($l, $row, 'unit_price', true, -self::MONEY, self::MONEY, $k);
        $this->num($l, $row, 'discount', false, -self::MONEY, self::MONEY, $k);
        $this->num($l, $row, 'tax_rate', false, 0, 100, $k);
        $this->num($l, $row, 'tax_amount', false, -self::MONEY, self::MONEY, $k);
        $this->num($l, $row, 'line_total', true, -self::MONEY, self::MONEY, $k);
        $this->int($l, $row, 'kot_no', false, 0, 65535, $k);
        $this->str($l, $row, 'note', 255, false, $k);

        $addons = $l['addons'] ?? [];
        if (! is_array($addons) || ! array_is_list($addons) || count($addons) > 30) {
            $this->fail("{$k}.addons", 'At most 30 add-ons.');
        } else {
            foreach ($addons as $j => $a) {
                $ak = "{$k}.addons.{$j}";
                if (! is_array($a)) {
                    $this->fail($ak, 'Must be an object.');

                    continue;
                }
                $arow = [];
                $this->int($a, $arow, 'addon_id', true, 1, PHP_INT_MAX, $ak);
                $this->str($a, $arow, 'name', 80, true, $ak);
                $this->num($a, $arow, 'price', true, -self::MONEY, self::MONEY, $ak);
                $row['addons'][$j] = $arow;
            }
        }

        return $row;
    }

    // ---- primitive checks: each copies the value into $out when valid

    /**
     * @param  array<string, mixed>  $in
     * @param  array<string, mixed>  $out
     */
    private function uuid(array $in, array &$out, string $f, string $p = ''): void
    {
        $v = $in[$f] ?? null;
        is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v)
            ? $out[$f] = strtolower($v) : $this->fail($this->key($p, $f), 'Must be a UUID.');
    }

    /**
     * @param  array<string, mixed>  $in
     * @param  array<string, mixed>  $out
     */
    private function str(array $in, array &$out, string $f, int $max, bool $required, string $p = ''): void
    {
        $v = $in[$f] ?? null;
        if ($v === null || $v === '') {
            $required ? $this->fail($this->key($p, $f), 'Required.') : (array_key_exists($f, $in) && $out[$f] = null);

            return;
        }
        is_string($v) && mb_strlen($v) <= $max ? $out[$f] = $v : $this->fail($this->key($p, $f), "Must be text of at most {$max} characters.");
    }

    /**
     * @param  array<string, mixed>  $in
     * @param  array<string, mixed>  $out
     * @param  array<int, string>  $allowed
     */
    private function in(array $in, array &$out, string $f, array $allowed, string $p = ''): void
    {
        $v = $in[$f] ?? null;
        in_array($v, $allowed, true) ? $out[$f] = $v : $this->fail($this->key($p, $f), 'Must be one of: '.implode(', ', $allowed).'.');
    }

    /**
     * @param  array<string, mixed>  $in
     * @param  array<string, mixed>  $out
     */
    private function int(array $in, array &$out, string $f, bool $required, int $min = 1, int $max = PHP_INT_MAX, string $p = ''): void
    {
        $v = $in[$f] ?? null;
        if ($v === null) {
            $required ? $this->fail($this->key($p, $f), 'Required.') : (array_key_exists($f, $in) && $out[$f] = null);

            return;
        }
        $ok = (is_int($v) || (is_string($v) && ctype_digit($v))) && (int) $v >= $min && (int) $v <= $max;
        $ok ? $out[$f] = (int) $v : $this->fail($this->key($p, $f), 'Must be a whole number.');
    }

    /**
     * @param  array<string, mixed>  $in
     * @param  array<string, mixed>  $out
     */
    private function num(array $in, array &$out, string $f, bool $required, float $min = -self::MONEY, float $max = self::MONEY, string $p = ''): void
    {
        $v = $in[$f] ?? null;
        if ($v === null) {
            $required && $this->fail($this->key($p, $f), 'Required.');

            return;
        }
        $ok = (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) && (float) $v >= $min && (float) $v <= $max;
        $ok ? $out[$f] = $v : $this->fail($this->key($p, $f), "Must be a number between {$min} and {$max}.");
    }

    /**
     * @param  array<string, mixed>  $in
     * @param  array<string, mixed>  $out
     */
    private function date(array $in, array &$out, string $f): void
    {
        $v = $in[$f] ?? null;
        try {
            if (! is_string($v) || $v === '') {
                $this->fail($f, 'Must be a date-time.');

                return;
            }
            new DateTimeImmutable($v);
            $out[$f] = $v;
        } catch (Throwable) {
            $this->fail($f, 'Must be a date-time.');
        }
    }

    /**
     * @param  array<string, mixed>  $in
     * @param  array<string, mixed>  $out
     */
    private function ymd(array $in, array &$out, string $f): void
    {
        $v = $in[$f] ?? null;
        $d = is_string($v) ? DateTimeImmutable::createFromFormat('!Y-m-d', $v) : false;
        $d && $d->format('Y-m-d') === $v ? $out[$f] = $v : $this->fail($f, 'Must be a date as YYYY-MM-DD.');
    }

    private function key(string $prefix, string $field): string
    {
        return $prefix === '' ? $field : "{$prefix}.{$field}";
    }

    private function fail(string $key, string $message): null
    {
        $this->errors[$key][] = $message;

        return null;
    }
}
