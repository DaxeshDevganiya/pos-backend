<?php

namespace App\Contracts;

/**
 * Turns menu photos into a draft menu. Draft shape:
 * {"categories":[{"name":"Beverages","items":[{"name":"Chai","price":"20.00","is_veg":true,"confidence":92,
 *   "variants":[{"label":"Half","price":"10.00"}]}]}]}
 */
interface MenuAiParser
{
    /**
     * @param  array<int, string>  $imagePaths  paths on the local disk
     * @return array{confidence: float, draft: array<string, mixed>}
     */
    public function parse(array $imagePaths): array;
}
