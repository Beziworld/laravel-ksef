<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Events;

use Beziworld\Ksef\Data\InvoiceMetadata;
use Beziworld\Ksef\Fa3\InvoiceDocument;

/**
 * Dispatched for every invoice downloaded by the incremental synchronisation.
 *
 * The same invoice can be delivered more than once (an interrupted run, or
 * invoices sharing the permanent storage timestamp at a window boundary), so
 * listeners must deduplicate by $metadata->ksefNumber.
 */
final readonly class InvoiceReceived
{
    /**
     * @param string $subjectType Subject2 for received invoices, Subject1 for issued, Subject3 or SubjectAuthorized.
     */
    public function __construct(
        public InvoiceMetadata $metadata,
        public string $xml,
        public string $subjectType = 'Subject2',
    ) {}

    /**
     * Parses the invoice XML into a read-only FA(3) document.
     */
    public function document(): InvoiceDocument
    {
        return InvoiceDocument::fromXml($this->xml, $this->metadata->ksefNumber);
    }
}
