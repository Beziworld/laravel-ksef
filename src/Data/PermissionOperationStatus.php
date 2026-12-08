<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Data;

/**
 * Status of an asynchronous permission grant or revocation.
 *
 * Codes: 100 accepted, 200 succeeded, 400-550 failed (550 cancelled by the
 * system, retry later).
 */
final readonly class PermissionOperationStatus
{
    /**
     * @param list<string> $details
     */
    public function __construct(
        public int $code,
        public ?string $description,
        public array $details = [],
    ) {}

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $status = is_array($data['status'] ?? null) ? $data['status'] : [];

        return new self(
            code: is_numeric($status['code'] ?? null) ? (int) $status['code'] : 0,
            description: is_string($status['description'] ?? null) ? $status['description'] : null,
            details: array_values(array_filter(is_array($status['details'] ?? null) ? $status['details'] : [], is_string(...))),
        );
    }

    public function isProcessing(): bool
    {
        return $this->code === 100;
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
