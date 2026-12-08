<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Data;

/**
 * A batch session whose package was uploaded and closed.
 *
 * $invoiceHashes maps the file names in the package to the Base64 SHA-256
 * of each invoice, which identifies the invoices in the session results.
 */
final readonly class BatchSession
{
    /**
     * @param array<string, string> $invoiceHashes
     */
    public function __construct(
        public string $referenceNumber,
        public int $partCount,
        public array $invoiceHashes,
    ) {}
}
