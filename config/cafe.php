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
];
