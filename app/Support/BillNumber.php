<?php

namespace App\Support;

use Carbon\CarbonInterface;
use InvalidArgumentException;

/** Bill numbers are generated on the device: {device_code}-{yyMMdd}-{seq}, so offline devices never clash. */
final class BillNumber
{
    public static function make(string $deviceCode, CarbonInterface $businessDate, int $seq): string
    {
        if ($seq < 1 || $deviceCode === '') {
            throw new InvalidArgumentException('Device code and a positive sequence are required.');
        }

        return sprintf('%s-%s-%04d', $deviceCode, $businessDate->format('ymd'), $seq);
    }

    /** @return array{device_code: string, date: string, seq: int} date is yymmdd */
    public static function parse(string $billNo): array
    {
        if (! preg_match('/^(.+)-(\d{6})-(\d+)$/', $billNo, $m)) {
            throw new InvalidArgumentException("Invalid bill number: {$billNo}");
        }

        return ['device_code' => $m[1], 'date' => $m[2], 'seq' => (int) $m[3]];
    }
}
