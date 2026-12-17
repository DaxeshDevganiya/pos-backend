<?php

return [
    'otp' => [
        'length' => 6,
        'ttl' => 300,           // seconds
        'max_attempts' => 5,    // wrong codes before the OTP is burned
        // Local convenience only (never honoured in production): always issue this code instead of a random one.
        'fixed_code' => env('CAFE_OTP_FIXED_CODE'),
    ],
    'pin' => [
        'length' => 4,
        'max_attempts' => 5,
        'lock_seconds' => 300,
    ],
    'entitlements' => [
        'cache_ttl' => 300,     // seconds
    ],
    'billing' => [
        'gateway' => env('CAFE_BILLING_GATEWAY', 'fake'),
        'webhook_secret' => env('CAFE_BILLING_WEBHOOK_SECRET', 'local-webhook-secret'),
        'gst_rate' => '18',      // % GST charged on top of plan price
        'max_attempts' => 4,     // first charge + 3 daily retries, then past_due
        'retry_every_hours' => 24,
        'grace_days' => 7,       // past_due keeps paid features this long, then expired
    ],
    'menu' => [
        'price_alert_pct' => 20,       // price change above this % raises menu.price_changed alert
        'ocr_min_confidence' => 70,    // on-device OCR below this goes to the AI fallback
        'scan_max_images' => 5,
    ],
    'day_close' => [
        'short_alert' => 100,          // counted cash short by more than this (rupees) raises a cash_mismatch alert
    ],
];
