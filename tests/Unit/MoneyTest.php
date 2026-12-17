<?php

namespace Tests\Unit;

use App\Support\BillNumber;
use App\Support\Money;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    public function test_parsing_and_formatting(): void
    {
        $this->assertSame('120.50', Money::from('120.5')->toDecimal());
        $this->assertSame('0.30', Money::from(0.1 + 0.2)->toDecimal());
        $this->assertSame('-3.20', Money::from('-3.2')->toDecimal());
        $this->assertSame('1.01', Money::from('1.005')->toDecimal());
    }

    public function test_arithmetic_tax_and_rounding(): void
    {
        $line = Money::from('59.99')->times('3');
        $this->assertSame('179.97', $line->toDecimal());
        $this->assertSame('9.00', $line->percent('5')->toDecimal());
        $this->assertSame('4.76', Money::from('100')->inclusiveTax('5')->toDecimal());
        $this->assertSame('1.50', Money::from('3')->times('0.5')->toDecimal());

        [$a, $b] = Money::from('9.01')->split();
        $this->assertSame('9.01', $a->add($b)->toDecimal());

        [$total, $off] = Money::from('105.40')->roundToRupee();
        $this->assertSame(['105.00', '-0.40'], [$total->toDecimal(), $off->toDecimal()]);
        [$total, $off] = Money::from('105.50')->roundToRupee();
        $this->assertSame(['106.00', '0.50'], [$total->toDecimal(), $off->toDecimal()]);
    }

    public function test_bill_number(): void
    {
        $no = BillNumber::make('D1', Carbon::parse('2026-12-17'), 7);
        $this->assertSame('D1-261217-0007', $no);
        $this->assertSame(['device_code' => 'D1', 'date' => '261217', 'seq' => 7], BillNumber::parse($no));
    }
}
