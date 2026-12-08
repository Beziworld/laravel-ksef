<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Data;

use Carbon\CarbonImmutable;

/**
 * Invoice processed in a session, as listed by the session invoice query.
 *
 * Use $invoiceHash or $invoiceFileName to match batch results with the
 * submitted files.
 */
final readonly class SessionInvoice
{
    /**
     * @param array<array-key, mixed> $raw
     */
    public function __construct(
        public string $referenceNumber,
        public ?int $ordinalNumber,
        public ?string $invoiceNumber,
        public ?string $ksefNumber,
        public ?string $invoiceHash,
        public ?string $invoiceFileName,
        public ?CarbonImmutable $acquisitionDate,
        public ?string $invoicingMode,
        public InvoiceStatus $status,
        public array $raw = [],
    ) {}

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $string = static fn(string $key): ?string => is_string($data[$key] ?? null) && $data[$key] !== '' ? $data[$key] : null;

        return new self(
            referenceNumber: $string('referenceNumber') ?? '',
            ordinalNumber: is_numeric($data['ordinalNumber'] ?? null) ? (int) $data['ordinalNumber'] : null,
            invoiceNumber: $string('invoiceNumber'),
            ksefNumber: $string('ksefNumber'),
            invoiceHash: $string('invoiceHash'),
            invoiceFileName: $string('invoiceFileName'),
            acquisitionDate: ($date = $string('acquisitionDate')) !== null ? CarbonImmutable::parse($date) : null,
            invoicingMode: $string('invoicingMode'),
            status: InvoiceStatus::fromArray($data),
            raw: $data,
        );
    }
}
