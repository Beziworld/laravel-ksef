<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Data;

use Carbon\CarbonImmutable;

/**
 * Invoice found by the metadata query (an issued or a received invoice).
 */
final readonly class InvoiceMetadata
{
    /**
     * @param array<array-key, mixed> $raw
     */
    public function __construct(
        public string $ksefNumber,
        public ?string $invoiceNumber,
        public ?CarbonImmutable $issueDate,
        public ?CarbonImmutable $invoicingDate,
        public ?string $sellerNip,
        public ?string $sellerName,
        public ?string $buyerIdentifier,
        public ?string $buyerName,
        public ?float $netAmount,
        public ?float $vatAmount,
        public ?float $grossAmount,
        public ?string $currency,
        public ?string $invoiceType,
        public array $raw = [],
        public ?CarbonImmutable $acquisitionDate = null,
        public ?CarbonImmutable $permanentStorageDate = null,
    ) {}

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $seller = is_array($data['seller'] ?? null) ? $data['seller'] : [];
        $buyer = is_array($data['buyer'] ?? null) ? $data['buyer'] : [];
        $identifier = is_array($buyer['identifier'] ?? null) ? $buyer['identifier'] : [];
        $string = static fn(array $source, string $key): ?string => is_scalar($source[$key] ?? null) && (string) $source[$key] !== '' ? (string) $source[$key] : null;
        $float = static fn(string $key): ?float => is_numeric($data[$key] ?? null) ? (float) $data[$key] : null;
        $date = static fn(string $key): ?CarbonImmutable => ($value = $string($data, $key)) !== null ? CarbonImmutable::parse($value) : null;

        return new self(
            ksefNumber: $string($data, 'ksefNumber') ?? '',
            invoiceNumber: $string($data, 'invoiceNumber'),
            issueDate: $date('issueDate'),
            invoicingDate: $date('invoicingDate'),
            sellerNip: $string($seller, 'nip'),
            sellerName: $string($seller, 'name'),
            buyerIdentifier: $string($identifier, 'value'),
            buyerName: $string($buyer, 'name'),
            netAmount: $float('netAmount'),
            vatAmount: $float('vatAmount'),
            grossAmount: $float('grossAmount'),
            currency: $string($data, 'currency'),
            invoiceType: $string($data, 'invoiceType'),
            raw: $data,
            acquisitionDate: $date('acquisitionDate'),
            permanentStorageDate: $date('permanentStorageDate'),
        );
    }
}
