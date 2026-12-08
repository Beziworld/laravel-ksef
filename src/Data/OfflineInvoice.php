<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Data;

use Beziworld\Ksef\Enums\OfflineMode;
use Carbon\CarbonImmutable;

/**
 * Invoice issued in offline mode, waiting for submission to KSeF.
 *
 * Store $xml exactly as it is: both QR codes contain its SHA-256 hash, so the
 * document sent later must be byte-for-byte identical. Print KOD I with the
 * label "OFFLINE" until KSeF assigns the number, and KOD II with the label
 * "CERTYFIKAT".
 */
final readonly class OfflineInvoice
{
    public const string LABEL_OFFLINE = 'OFFLINE';

    public const string LABEL_CERTIFICATE = 'CERTYFIKAT';

    public function __construct(
        public string $xml,
        public string $hash,
        public string $sellerNip,
        public CarbonImmutable $issueDate,
        public OfflineMode $mode,
        public string $verificationUrl,
        public string $certificateUrl,
    ) {}
}
