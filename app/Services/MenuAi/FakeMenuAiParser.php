<?php

namespace App\Services\MenuAi;

use App\Contracts\MenuAiParser;
use RuntimeException;

/** Local/test stand-in for the Gemini parser: a fixed draft, or an exception when $fail is set. */
class FakeMenuAiParser implements MenuAiParser
{
    public ?string $fail = null;

    public function parse(array $imagePaths): array
    {
        if ($this->fail !== null) {
            throw new RuntimeException($this->fail);
        }

        return ['confidence' => 88.5, 'draft' => ['categories' => [
            ['name' => 'Beverages', 'items' => [
                ['name' => 'Masala Chai', 'price' => '20.00', 'is_veg' => true, 'confidence' => 95],
                ['name' => 'Cold Coffee', 'price' => '80.00', 'is_veg' => true, 'confidence' => 81, 'variants' => [
                    ['label' => 'Regular', 'price' => '80.00'], ['label' => 'Large', 'price' => '110.00'],
                ]],
            ]],
            ['name' => 'Snacks', 'items' => [
                ['name' => 'Samosa', 'price' => '15.00', 'is_veg' => true, 'confidence' => 62],
            ]],
        ]]];
    }
}
