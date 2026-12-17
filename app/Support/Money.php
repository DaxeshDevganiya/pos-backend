<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Immutable money value held as integer paise: no float drift. Rates are percentages ("5", "2.5", "18.00").
 * Rounding is half-up (away from zero), the way receipts are normally rounded.
 */
final class Money
{
    private function __construct(private readonly int $paise) {}

    public static function zero(): self
    {
        return new self(0);
    }

    public static function fromPaise(int $paise): self
    {
        return new self($paise);
    }

    /** Parse a decimal string/int/float such as "120.50", 120 or "-3.2". Max 2 meaningful decimals. */
    public static function from(string|int|float|self $amount): self
    {
        if ($amount instanceof self) {
            return $amount;
        }

        $s = is_float($amount) ? number_format($amount, 4, '.', '') : trim((string) $amount);

        if (! preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $s, $m)) {
            throw new InvalidArgumentException("Invalid money amount: {$s}");
        }

        $fraction = str_pad($m[3] ?? '', 3, '0');
        $paise = ((int) $m[2]) * 100 + (int) substr($fraction, 0, 2);

        if ((int) $fraction[2] >= 5) {
            $paise++;
        }

        return new self($m[1] === '-' ? -$paise : $paise);
    }

    public function paise(): int
    {
        return $this->paise;
    }

    /** DECIMAL(12,2)-ready string, e.g. "120.50". */
    public function toDecimal(): string
    {
        $abs = abs($this->paise);

        return ($this->paise < 0 ? '-' : '').intdiv($abs, 100).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    public function add(self ...$others): self
    {
        return new self($this->paise + array_sum(array_map(fn (self $m) => $m->paise, $others)));
    }

    public function sub(self $other): self
    {
        return new self($this->paise - $other->paise);
    }

    public function negate(): self
    {
        return new self(-$this->paise);
    }

    /** Multiply by a quantity with up to 3 decimals ("1.500"). */
    public function times(string|int $qty): self
    {
        $thousandths = self::scaled((string) $qty, 3);

        return new self(self::divRound($this->paise * $thousandths, 1000));
    }

    /** This amount × rate% (rate with up to 2 decimals, e.g. "5", "2.50"). */
    public function percent(string|int $rate): self
    {
        $basisPoints = self::scaled((string) $rate, 2);

        return new self(self::divRound($this->paise * $basisPoints, 10000));
    }

    /** Tax contained in a tax-inclusive amount at the given rate. */
    public function inclusiveTax(string|int $rate): self
    {
        $basisPoints = self::scaled((string) $rate, 2);

        return new self(self::divRound($this->paise * $basisPoints, 10000 + $basisPoints));
    }

    /**
     * Split into two halves (CGST/SGST); the odd paisa goes to the first part so the sum is exact.
     *
     * @return array{0: self, 1: self}
     */
    public function split(): array
    {
        $second = intdiv($this->paise, 2);

        return [new self($this->paise - $second), new self($second)];
    }

    /**
     * Round to the nearest whole rupee; returns [rounded total, round_off adjustment].
     *
     * @return array{0: self, 1: self}
     */
    public function roundToRupee(): array
    {
        $rounded = new self(self::divRound($this->paise, 100) * 100);

        return [$rounded, $rounded->sub($this)];
    }

    public function equals(self $other): bool
    {
        return $this->paise === $other->paise;
    }

    public function isZero(): bool
    {
        return $this->paise === 0;
    }

    public function isNegative(): bool
    {
        return $this->paise < 0;
    }

    public function __toString(): string
    {
        return $this->toDecimal();
    }

    /** "12.5" → 12500 when $scale = 3. */
    private static function scaled(string $value, int $scale): int
    {
        if (! preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', trim($value), $m)) {
            throw new InvalidArgumentException("Invalid number: {$value}");
        }

        $fraction = substr(str_pad($m[3] ?? '', $scale, '0'), 0, $scale);
        $n = ((int) $m[2]) * (10 ** $scale) + (int) $fraction;

        return $m[1] === '-' ? -$n : $n;
    }

    /** Integer division rounding half away from zero. */
    private static function divRound(int $numerator, int $denominator): int
    {
        $sign = $numerator < 0 ? -1 : 1;

        return $sign * intdiv(abs($numerator) * 2 + $denominator, $denominator * 2);
    }
}
