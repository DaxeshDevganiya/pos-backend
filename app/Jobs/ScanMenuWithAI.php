<?php

namespace App\Jobs;

use App\Contracts\MenuAiParser;
use App\Enums\ActivityLogActorType;
use App\Enums\MenuScanStatus;
use App\Models\MenuScan;
use App\Services\ActivityLogger;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ScanMenuWithAI implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60];

    public int $timeout = 120;

    public function __construct(public readonly int $tenantId, public readonly int $scanId)
    {
        $this->onQueue('ai');
    }

    public function handle(MenuAiParser $parser): void
    {
        TenantContext::run($this->tenantId, function () use ($parser) {
            $scan = MenuScan::findOrFail($this->scanId);

            if ($scan->status !== MenuScanStatus::Uploaded && $scan->status !== MenuScanStatus::Processing) {
                return;   // already handled (retry after success, or confirmed)
            }

            $scan->update(['status' => MenuScanStatus::Processing]);
            $result = $parser->parse($scan->image_paths);

            $scan->update([
                'status' => MenuScanStatus::Review, 'draft' => $result['draft'],
                'ocr_confidence' => min(100, max(0, $result['confidence'])), 'error' => null,
            ]);
        });
    }

    public function failed(?Throwable $e): void
    {
        TenantContext::run($this->tenantId, function () use ($e) {
            $scan = MenuScan::find($this->scanId);
            $error = mb_substr($e?->getMessage() ?: 'AI scan failed', 0, 255);
            $scan?->update(['status' => MenuScanStatus::Failed, 'error' => $error]);

            app(ActivityLogger::class)->log('menu.scan_failed', ['error' => $error], $scan, [
                'tenant_id' => $this->tenantId, 'actor' => null, 'actor_type' => ActivityLogActorType::System,
            ]);
        });
    }
}
