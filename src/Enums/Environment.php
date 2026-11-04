<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Enums;

/**
 * KSeF 2.0 environments.
 */
enum Environment: string
{
    case Test = 'test';
    case Demo = 'demo';
    case Production = 'production';

    public function apiUrl(): string
    {
        return match ($this) {
            self::Test => 'https://api-test.ksef.mf.gov.pl/v2',
            self::Demo => 'https://api-demo.ksef.mf.gov.pl/v2',
            self::Production => 'https://api.ksef.mf.gov.pl/v2',
        };
    }

    /**
     * Base of the invoice verification links encoded in the QR code (KOD I).
     */
    public function qrUrl(): string
    {
        return match ($this) {
            self::Test => 'https://qr-test.ksef.mf.gov.pl',
            self::Demo => 'https://qr-demo.ksef.mf.gov.pl',
            self::Production => 'https://qr.ksef.mf.gov.pl',
        };
    }
}
