<?php

namespace App\Contracts;

/**
 * Turns a voice transcript ("2000 milk") or a bill photo into a suggested expense.
 * Result: {"amount": "2000.00", "category_code": "raw_material", "note": "milk", "mode": "cash"|null,
 *          "gst_amount": null|"18.00", "confidence": 0-100}
 */
interface ExpenseAiParser
{
    /** @return array<string, mixed> */
    public function parseText(string $text): array;

    /** @return array<string, mixed> */
    public function parseImage(string $path): array;
}
