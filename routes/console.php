<?php

use App\Jobs\CheckUnsyncedDevices;
use App\Jobs\CleanupMenuPhotos;
use App\Jobs\RecalculateYesterday;
use App\Jobs\RetryFailedWhatsApp;
use App\Jobs\SendDailyReminders;
use App\Jobs\SendNightlySummaries;
use App\Jobs\SendTabStatements;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Functional spec section 19. Clock jobs run on India time; the nightly summary checks each tenant's own timezone hourly.
Schedule::command('subscriptions:process')->hourly();
Schedule::job(new RetryFailedWhatsApp)->everyFiveMinutes();
Schedule::job(new CheckUnsyncedDevices)->everyFifteenMinutes();
Schedule::job(new SendNightlySummaries)->hourly();
Schedule::job(new RecalculateYesterday)->dailyAt('02:00')->timezone('Asia/Kolkata');
Schedule::job(new CleanupMenuPhotos)->dailyAt('03:00')->timezone('Asia/Kolkata');
Schedule::job(new SendTabStatements)->monthlyOn(1, '09:00')->timezone('Asia/Kolkata');
Schedule::job(new SendDailyReminders)->dailyAt('10:00')->timezone('Asia/Kolkata');
