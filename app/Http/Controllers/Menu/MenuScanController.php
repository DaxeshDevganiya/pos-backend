<?php

namespace App\Http\Controllers\Menu;

use App\Enums\MenuScanSource;
use App\Enums\MenuScanStatus;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Jobs\ScanMenuWithAI;
use App\Models\Category;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\MenuScan;
use App\Models\TaxRate;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Entitlements;
use App\Support\Money;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MenuScanController extends Controller
{
    public function __construct(private readonly ActivityLogger $activity, private readonly Entitlements $entitlements) {}

    /**
     * Photos plus the phone's OCR result. Good OCR goes straight to review; weak or missing OCR is queued for the AI.
     * Every scan counts against the plan's ai_menu_scan limit.
     */
    public function store(Request $request): JsonResponse
    {
        $tenantId = (int) TenantContext::current();
        $data = $request->validate([
            'images' => ['required', 'array', 'min:1', 'max:'.config('cafe.menu.scan_max_images')],
            'images.*' => ['image', 'max:8192'],
            'ocr_confidence' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'draft' => ['nullable', 'array'],
        ]);

        $this->entitlements->consume($tenantId, 'ai_menu_scan');

        $paths = array_map(fn ($file) => $file->store("menu-scans/{$tenantId}", 'local'), $data['images']);
        $confidence = isset($data['ocr_confidence']) ? (float) $data['ocr_confidence'] : null;
        $ocrGood = $confidence !== null && ! empty($data['draft']) && $confidence >= (float) config('cafe.menu.ocr_min_confidence');

        $scan = MenuScan::create([
            'user_id' => $request->user() instanceof User ? $request->user()->getKey() : null,
            'source' => $ocrGood ? MenuScanSource::Ocr : MenuScanSource::Ai,
            'status' => $ocrGood ? MenuScanStatus::Review : MenuScanStatus::Uploaded,
            'image_paths' => $paths, 'ocr_confidence' => $confidence, 'draft' => $ocrGood ? $data['draft'] : null,
        ]);

        $this->activity->log('menu.scan_started', ['images' => count($paths)], $scan);
        if ($confidence !== null) {
            $this->activity->log('menu.scan_ocr_done', ['confidence' => $confidence, 'items_found' => self::countItems($data['draft'] ?? [])], $scan);
        }
        if (! $ocrGood) {
            $this->activity->log('menu.scan_ai_fallback', ['reason' => $confidence === null ? 'no_ocr' : 'low_confidence'], $scan);
            ScanMenuWithAI::dispatch($tenantId, $scan->id)->afterCommit();
        }

        return response()->json(['data' => $this->present($scan->refresh())], 202);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->present(MenuScan::findOrFail($id))]);
    }

    /** Saves the reviewed draft (or the stored one) as categories/items/variants in one transaction. */
    public function confirm(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'categories' => ['sometimes', 'array', 'min:1'],
            'categories.*.name' => ['required', 'string', 'max:120'],
            'categories.*.items' => ['required', 'array', 'min:1'],
            'categories.*.items.*.name' => ['required', 'string', 'max:150'],
            'categories.*.items.*.price' => ['required_without:categories.*.items.*.variants', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
            'categories.*.items.*.short_code' => ['nullable', 'string', 'max:20'],
            'categories.*.items.*.is_veg' => ['nullable', 'boolean'],
            'categories.*.items.*.variants' => ['sometimes', 'array'],
            'categories.*.items.*.variants.*.label' => ['required', 'string', 'max:60'],
            'categories.*.items.*.variants.*.price' => ['required', 'numeric', 'min:0', 'max:9999999999'],
        ]);

        $scan = DB::transaction(function () use ($id, $data) {
            $scan = MenuScan::lockForUpdate()->findOrFail($id);

            if ($scan->status !== MenuScanStatus::Review) {
                throw new ApiException('scan_not_ready', 'This scan is not waiting for review.', 409, ['status' => $scan->status->value]);
            }

            $categories = $data['categories'] ?? ($scan->draft['categories'] ?? []);
            if ($categories === []) {
                throw new ApiException('scan_empty', 'Nothing to save.', 422);
            }

            $created = $this->createMenu($categories);
            $scan->update(['status' => MenuScanStatus::Confirmed, 'items_created' => $created]);

            return $scan;
        });

        $this->activity->log('menu.scan_confirmed', ['items_created' => $scan->items_created], $scan);

        return response()->json(['data' => $this->present($scan)]);
    }

    /** @param array<int, array<string, mixed>> $categories */
    private function createMenu(array $categories): int
    {
        $taxId = TaxRate::where('is_default', true)->value('id');
        $existing = Category::get(['id', 'name'])->keyBy(fn ($c) => mb_strtolower(trim($c->name)));
        $nextSort = (int) Category::max('sort');
        $count = 0;

        foreach ($categories as $cat) {
            $category = $existing->get(mb_strtolower(trim($cat['name'])))
                ?? Category::create(['client_uuid' => (string) Str::uuid7(), 'name' => trim($cat['name']), 'sort' => ++$nextSort, 'tax_rate_id' => $taxId]);

            foreach ($cat['items'] as $i => $row) {
                $variants = $row['variants'] ?? [];
                $price = isset($row['price'])
                    ? Money::from((string) $row['price'])
                    : Money::fromPaise(min(array_map(fn ($v) => Money::from((string) $v['price'])->paise(), $variants)));

                $item = Item::create([
                    'client_uuid' => (string) Str::uuid7(), 'category_id' => $category->id, 'name' => trim($row['name']),
                    'short_code' => $row['short_code'] ?? null, 'price' => $price->toDecimal(),
                    'is_veg' => $row['is_veg'] ?? null, 'has_variants' => $variants !== [], 'sort' => $i,
                ]);

                foreach ($variants as $j => $v) {
                    ItemVariant::create([
                        'client_uuid' => (string) Str::uuid7(), 'item_id' => $item->id, 'label' => trim($v['label']),
                        'price' => Money::from((string) $v['price'])->toDecimal(), 'sort' => $j,
                    ]);
                }
                $count++;
            }
        }

        return $count;
    }

    /** @param array<string, mixed> $draft */
    private static function countItems(array $draft): int
    {
        return array_sum(array_map(fn ($c) => count($c['items'] ?? []), $draft['categories'] ?? []));
    }

    /** @return array<string, mixed> */
    private function present(MenuScan $scan): array
    {
        return collect($scan->toArray())->except(['image_paths'])->put('images', count($scan->image_paths))->all();
    }
}
