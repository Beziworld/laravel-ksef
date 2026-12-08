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
    | Certificate authentication (XAdES)
    |--------------------------------------------------------------------------
    |
    | Instead of a KSeF token the application can sign the authentication
    | request with a qualified certificate (personal or company seal) or a KSeF
    | certificate of the Authentication type. Requires the optional package
    | beziworld/laravel-xades.
    |
    | "auth_method" is "token" or "certificate"; when empty, the token is used
    | if KSEF_TOKEN is set and the certificate otherwise.
    |
    | "path" points to a PKCS#12 bundle (.p12/.pfx, "password" unlocks it) or
    | to a PEM certificate with the PEM private key in "key" ("password" is
    | then the key passphrase). Both may also hold the PEM content itself.
    |
    | "subject_identifier" is "certificateSubject" (KSeF reads the NIP or
    | PESEL from the certificate) or "certificateFingerprint" (permissions were
    | granted to the SHA-256 fingerprint of the certificate). "verify_chain"
    | makes KSeF check the chain and revocation status on the TEST environment,
    | which otherwise accepts self-signed certificates.
    |
    */

    'auth_method' => env('KSEF_AUTH_METHOD'),

    'certificate' => [
        'path' => env('KSEF_CERTIFICATE_PATH'),
        'key' => env('KSEF_CERTIFICATE_KEY'),
        'password' => env('KSEF_CERTIFICATE_PASSWORD'),
        'subject_identifier' => env('KSEF_CERTIFICATE_SUBJECT', 'certificateSubject'),
        'verify_chain' => (bool) env('KSEF_VERIFY_CERTIFICATE_CHAIN', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Offline invoicing (KOD II)
    |--------------------------------------------------------------------------
    |
    | Invoices issued in offline mode carry a second QR code (KOD II) signed
    | with a KSeF certificate of the Offline type. The values follow the same
    | rules as the authentication certificate: a PKCS#12 bundle, or a PEM
    | certificate with a PEM private key, as paths or as content.
    |
    */

    'offline_certificate' => [
        'path' => env('KSEF_OFFLINE_CERTIFICATE_PATH'),
        'key' => env('KSEF_OFFLINE_CERTIFICATE_KEY'),
        'password' => env('KSEF_OFFLINE_CERTIFICATE_PASSWORD'),
    ],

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

    /*
    |--------------------------------------------------------------------------
    | Retries and logging
    |--------------------------------------------------------------------------
    |
    | Connection errors and 5xx responses of read-only requests (status and
    | UPO polling, downloads, queries, authentication status) are retried with
    | an exponential delay; attempts is the total number of tries, 1 disables
    | retrying. Opening sessions, sending invoices and granting permissions are
    | never repeated. HTTP 429 is not retried: the ApiException carries the
    | Retry-After value.
    |
    | Set a log channel to record the method, URL, status and duration of
    | every request. Bodies, headers, tokens and invoices are never logged.
    |
    */

    'retry' => [
        'attempts' => (int) env('KSEF_RETRY_ATTEMPTS', 3),
        'sleep' => (int) env('KSEF_RETRY_SLEEP', 200),
    ],

    'log' => [
        'channel' => env('KSEF_LOG_CHANNEL'),
    ],

];
