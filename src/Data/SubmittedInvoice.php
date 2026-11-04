<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Data;

/**
 * References of an invoice sent in an interactive session; use them to read its status and UPO.
 */
final readonly class SubmittedInvoice
{
    public function __construct(
        public string $sessionReferenceNumber,
        public string $invoiceReferenceNumber,
    ) {}
}
