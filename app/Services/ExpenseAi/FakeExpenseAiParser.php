<?php

namespace App\Services\ExpenseAi;

use App\Contracts\ExpenseAiParser;
use RuntimeException;

/** Local/test parser: keyword rules for text, a fixed receipt for photos. */
class FakeExpenseAiParser implements ExpenseAiParser
{
    public ?string $fail = null;

    private const KEYWORDS = [
        'raw_material' => ['milk', 'sugar', 'tea', 'coffee', 'bread', 'vegetable', 'paneer', 'oil'],
        'gas' => ['gas', 'cylinder'], 'rent' => ['rent'], 'salary' => ['salary', 'wages'],
        'electricity' => ['electricity', 'light bill', 'power'], 'repairs' => ['repair', 'plumber', 'mechanic'],
        'packaging' => ['cups', 'packaging', 'parcel box', 'bags'],
    ];

    public function parseText(string $text): array
    {
        $this->fail !== null && throw new RuntimeException($this->fail);

        $lower = mb_strtolower($text);
        preg_match('/(\d+(?:\.\d{1,2})?)/', str_replace(',', '', $lower), $m);
        $category = 'other';
        foreach (self::KEYWORDS as $code => $words) {
            foreach ($words as $w) {
                if (str_contains($lower, $w)) {
                    $category = $code;
                    break 2;
                }
            }
        }
        $note = trim(preg_replace('/\d+(?:\.\d{1,2})?|rs\.?|rupees?|₹/u', '', $lower) ?? '');

        return [
            'amount' => isset($m[1]) ? number_format((float) $m[1], 2, '.', '') : null,
            'category_code' => $category, 'note' => $note ?: null,
            'mode' => str_contains($lower, 'upi') ? 'upi' : (str_contains($lower, 'udhar') || str_contains($lower, 'credit') ? 'credit' : null),
            'gst_amount' => null, 'confidence' => isset($m[1]) ? ($category === 'other' ? 60 : 90) : 20,
        ];
    }

    public function parseImage(string $path): array
    {
        $this->fail !== null && throw new RuntimeException($this->fail);

        return ['amount' => '1180.00', 'category_code' => 'raw_material', 'note' => 'Supplier invoice', 'mode' => null, 'gst_amount' => '180.00', 'confidence' => 75];
    }
}
