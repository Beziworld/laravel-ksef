<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Data;

use Carbon\CarbonImmutable;

/**
 * One page of the invoice metadata query.
 *
 * isTruncated means KSeF stopped at its result limit; narrow the date
 * range, continuing from the last returned date, to read the rest.
 * permanentStorageHwmDate is returned for PermanentStorage queries: all
 * invoices stored up to that moment are complete and final.
 */
final readonly class InvoicePage
{
    /**
     * @param list<InvoiceMetadata> $invoices
     */
    public function __construct(
        public array $invoices,
        public bool $hasMore,
        public bool $isTruncated,
        public ?CarbonImmutable $permanentStorageHwmDate = null,
    ) {}

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $invoices = [];

        foreach (is_array($data['invoices'] ?? null) ? $data['invoices'] : [] as $invoice) {
            if (is_array($invoice)) {
                $invoices[] = InvoiceMetadata::fromArray($invoice);
            }
        }

        $hwm = is_string($data['permanentStorageHwmDate'] ?? null) && $data['permanentStorageHwmDate'] !== '' ? CarbonImmutable::parse($data['permanentStorageHwmDate']) : null;

        return new self($invoices, ($data['hasMore'] ?? false) === true, ($data['isTruncated'] ?? false) === true, $hwm);
    }
}
