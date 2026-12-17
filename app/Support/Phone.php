<?php

namespace App\Support;

final class Phone
{
    /** Digits only; an Indian number with +91/91/0 prefix is reduced to its 10 digits. */
    public static function normalize(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            return substr($digits, 2);
        }

        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            return substr($digits, 1);
        }

        return $digits;
    }

    public static function mask(string $phone): string
    {
        return strlen($phone) <= 4 ? '****' : substr($phone, 0, 2).str_repeat('*', strlen($phone) - 4).substr($phone, -2);
    }
}
