<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Environment
    |--------------------------------------------------------------------------
    |
    | "test" (api-test.ksef.mf.gov.pl, fictitious data), "demo" (pre-production
    | with real data structures) or "production".
    |
    */

    'environment' => env('KSEF_ENVIRONMENT', 'test'),

    /*
    |--------------------------------------------------------------------------
    | Context and credentials
    |--------------------------------------------------------------------------
    |
    | NIP of the taxpayer the application acts for and a KSeF token generated
    | in the KSeF application (Tokens) with the permissions the integration
    | needs, e.g. InvoiceWrite and InvoiceRead.
    |
    */

    'nip' => env('KSEF_NIP'),

    'token' => env('KSEF_TOKEN'),

    /*
    |--------------------------------------------------------------------------
    | Behaviour
    |--------------------------------------------------------------------------
    */

    'system_info' => env('KSEF_SYSTEM_INFO', 'Laravel KSeF'),

    'timeout' => (int) env('KSEF_TIMEOUT', 60),

    'cache' => [
        'store' => env('KSEF_CACHE_STORE'),
        'prefix' => 'ksef',
    ],

    'polling' => [
        'attempts' => (int) env('KSEF_POLL_ATTEMPTS', 30),
        'interval_ms' => (int) env('KSEF_POLL_INTERVAL_MS', 1000),
    ],

];
