<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Data;

use Carbon\CarbonImmutable;

/**
 * Permission of a natural person returned by the permission query.
 *
 * Pass $id to KsefClient::revokePermission() to revoke it.
 */
final readonly class Permission
{
    /**
     * @param array<array-key, mixed> $raw
     */
    public function __construct(
        public string $id,
        public string $permissionScope,
        public ?string $description,
        public ?string $permissionState,
        public ?string $authorizedIdentifierType,
        public ?string $authorizedIdentifier,
        public ?string $authorIdentifierType,
        public ?string $authorIdentifier,
        public ?CarbonImmutable $startDate,
        public bool $canDelegate,
        public array $raw = [],
    ) {}

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $string = static fn(array $source, string $key): ?string => is_string($source[$key] ?? null) && $source[$key] !== '' ? $source[$key] : null;
        $authorized = is_array($data['authorizedIdentifier'] ?? null) ? $data['authorizedIdentifier'] : [];
        $author = is_array($data['authorIdentifier'] ?? null) ? $data['authorIdentifier'] : [];

        return new self(
            id: $string($data, 'id') ?? '',
            permissionScope: $string($data, 'permissionScope') ?? '',
            description: $string($data, 'description'),
            permissionState: $string($data, 'permissionState'),
            authorizedIdentifierType: $string($authorized, 'type'),
            authorizedIdentifier: $string($authorized, 'value'),
            authorIdentifierType: $string($author, 'type'),
            authorIdentifier: $string($author, 'value'),
            startDate: ($start = $string($data, 'startDate')) !== null ? CarbonImmutable::parse($start) : null,
            canDelegate: ($data['canDelegate'] ?? false) === true,
            raw: $data,
        );
    }

    public function isActive(): bool
    {
        return $this->permissionState === 'Active';
    }
}
