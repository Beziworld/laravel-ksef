<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Data;

use Carbon\CarbonImmutable;

/**
 * Status of an interactive or batch session.
 *
 * Batch codes: 100 started, 150 processing, 200 processed, 405-445 errors
 * (440 cancelled). Interactive codes: 100 open, 170 closed and processing,
 * 200 processed, 415-445 errors. The session UPO is available after 200.
 */
final readonly class SessionStatus
{
    /**
     * @param list<string> $details
     * @param list<string> $upoReferences Reference numbers of the session UPO pages.
     * @param array<array-key, mixed> $raw
     */
    public function __construct(
        public int $code,
        public ?string $description,
        public array $details,
        public ?int $invoiceCount,
        public ?int $successfulInvoiceCount,
        public ?int $failedInvoiceCount,
        public array $upoReferences,
        public ?CarbonImmutable $dateCreated,
        public ?CarbonImmutable $validUntil,
        public array $raw = [],
    ) {}

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $status = is_array($data['status'] ?? null) ? $data['status'] : [];
        $upo = is_array($data['upo'] ?? null) ? $data['upo'] : [];
        $pages = is_array($upo['pages'] ?? null) ? $upo['pages'] : [];
        $int = static fn(string $key): ?int => is_numeric($data[$key] ?? null) ? (int) $data[$key] : null;
        $date = static fn(string $key): ?CarbonImmutable => is_string($data[$key] ?? null) && $data[$key] !== '' ? CarbonImmutable::parse($data[$key]) : null;
        $references = [];

        foreach ($pages as $page) {
            if (is_array($page) && is_string($page['referenceNumber'] ?? null)) {
                $references[] = $page['referenceNumber'];
            }
        }

        return new self(
            code: is_numeric($status['code'] ?? null) ? (int) $status['code'] : 0,
            description: is_string($status['description'] ?? null) ? $status['description'] : null,
            details: array_values(array_filter(is_array($status['details'] ?? null) ? $status['details'] : [], is_string(...))),
            invoiceCount: $int('invoiceCount'),
            successfulInvoiceCount: $int('successfulInvoiceCount'),
            failedInvoiceCount: $int('failedInvoiceCount'),
            upoReferences: $references,
            dateCreated: $date('dateCreated'),
            validUntil: $date('validUntil'),
            raw: $data,
        );
    }

    public function isProcessing(): bool
    {
        return in_array($this->code, [100, 150, 170], true);
    }

    public function isSuccessful(): bool
    {
        return $this->code === 200;
    }

    public function isFailed(): bool
    {
        return ! $this->isProcessing() && ! $this->isSuccessful();
    }
}
