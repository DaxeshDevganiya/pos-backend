<?php

namespace App\Console\Commands;

use App\Services\Billing\SubscriptionService;
use Illuminate\Console\Command;

class ProcessSubscriptions extends Command
{
    protected $signature = 'subscriptions:process';

    protected $description = 'Charge due trials and renewals, retry failures, move past_due and expired subscriptions';

    public function handle(SubscriptionService $subs): int
    {
        $s = $subs->processDue();
        $this->info("charged {$s['charged']}, failed {$s['failed']}, past_due {$s['past_due']}, expired {$s['expired']}");

        return self::SUCCESS;
    }
}
