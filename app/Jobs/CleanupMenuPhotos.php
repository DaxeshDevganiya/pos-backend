<?php

namespace App\Jobs;

use App\Jobs\Concerns\LogsJobRun;
use App\Models\MenuScan;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

/** 3 am: delete menu-scan photos older than 30 days; the scan row and its draft stay. */
class CleanupMenuPhotos implements ShouldQueue
{
    use LogsJobRun, Queueable;

    public const KEEP_DAYS = 30;

    public function __construct()
    {
        $this->onQueue('reports');
    }

    public function handle(): void
    {
        $scans = MenuScan::withoutGlobalScopes()->where('created_at', '<', now()->subDays(self::KEEP_DAYS))
            ->where('image_paths', '!=', '[]')->limit(1000)->get();

        $this->runEach('job.photo_cleanup', $scans, function (MenuScan $scan) {
            Storage::disk('local')->delete((array) $scan->image_paths);
            $scan->forceFill(['image_paths' => []])->save();

            return true;
        });
    }
}
