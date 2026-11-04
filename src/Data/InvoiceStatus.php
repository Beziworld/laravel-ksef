<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Data;

use Carbon\CarbonImmutable;

/**
 * Processing status of an invoice sent to KSeF.
 *
 * Codes: 100 accepted, 150 processing, 200 success (the KSeF number is
 * assigned), 440 duplicate, 450 semantic error, other 4xx/5xx failures.
 */
final readonly class InvoiceStatus
{
    /**
     * @param list<string> $details
     * @param array<array-key, mixed> $raw
     */
    public function __construct(
        public int $code,
        public ?string $description,
        public array $details,
        public ?string $ksefNumber,
        public ?string $invoiceNumber,
        public ?CarbonImmutable $acquisitionDate,
        public ?string $upoDownloadUrl,
        public array $raw = [],
    ) {}

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $status = is_array($data['status'] ?? null) ? $data['status'] : [];
        $string = static fn(string $key): ?string => is_string($data[$key] ?? null) && $data[$key] !== '' ? $data[$key] : null;

        return new self(
            code: is_numeric($status['code'] ?? null) ? (int) $status['code'] : 0,
            description: is_string($status['description'] ?? null) ? $status['description'] : null,
            details: array_values(array_filter(is_array($status['details'] ?? null) ? $status['details'] : [], is_string(...))),
            ksefNumber: $string('ksefNumber'),
            invoiceNumber: $string('invoiceNumber'),
            acquisitionDate: ($date = $string('acquisitionDate')) !== null ? CarbonImmutable::parse($date) : null,
            upoDownloadUrl: $string('upoDownloadUrl'),
            raw: $data,
        );
    }

    public function isProcessing(): bool
    {
        return in_array($this->code, [100, 150], true);
    }

    public function isAccepted(): bool
    {
        return $this->code === 200 && $this->ksefNumber !== null;
    }

    public function isDuplicate(): bool
    {
        return $this->code === 440;
    }

    public function isRejected(): bool
    {
        return ! $this->isProcessing() && ! $this->isAccepted();
    }
}
