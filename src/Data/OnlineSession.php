<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Data;

use Carbon\CarbonImmutable;

/**
 * An open interactive session with its symmetric encryption key.
 *
 * Keep the object (and the key) only in memory for the lifetime of the session.
 */
final readonly class OnlineSession
{
    public function __construct(
        public string $referenceNumber,
        public ?CarbonImmutable $validUntil,
        #[\SensitiveParameter]
        public string $symmetricKey,
        public string $initializationVector,
    ) {}
}
