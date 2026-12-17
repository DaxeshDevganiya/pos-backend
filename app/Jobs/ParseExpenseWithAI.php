<?php

namespace App\Jobs;

use App\Contracts\ExpenseAiParser;
use App\Services\ActivityLogger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Parses a voice transcript or bill photo into a suggested expense. The result waits in the cache for an hour
 * (GET /expenses/parse/{id}); nothing is saved until the user confirms by creating the expense.
 */
class ParseExpenseWithAI implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 90;

    public function __construct(public readonly int $tenantId, public readonly string $parseId, public readonly string $kind, public readonly string $input)
    {
        $this->onQueue('ai');
    }

    public static function key(int $tenantId, string $parseId): string
    {
        return "t:{$tenantId}:expense-parse:{$parseId}";
    }

    public function handle(ExpenseAiParser $parser, ActivityLogger $activity): void
    {
        $result = $this->kind === 'photo' ? $parser->parseImage($this->input) : $parser->parseText($this->input);

        if (! empty($result['category_code'])) {
            $result['category_id'] = DB::table('expense_categories')->where('code', $result['category_code'])
                ->where(fn ($q) => $q->where('tenant_id', $this->tenantId)->orWhereNull('tenant_id'))
                ->orderByRaw('tenant_id is null')->value('id');
        }
        $result['source'] = $this->kind === 'photo' ? 'photo' : 'voice';
        $this->kind === 'photo' && $result['photo_path'] = $this->input;

        Cache::put(self::key($this->tenantId, $this->parseId), ['status' => 'done', 'result' => $result], 3600);
        $activity->log($this->kind === 'photo' ? 'expense.photo_parsed' : 'expense.voice_parsed',
            ['parsed' => array_intersect_key($result, array_flip(['amount', 'category_code', 'mode', 'gst_amount'])), 'confidence' => $result['confidence'] ?? null],
            null, ['tenant_id' => $this->tenantId, 'actor' => null]);
    }

    public function failed(?Throwable $e): void
    {
        Cache::put(self::key($this->tenantId, $this->parseId), ['status' => 'failed', 'error' => mb_substr($e?->getMessage() ?? 'failed', 0, 200)], 3600);
    }
}
