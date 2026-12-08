<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Data;

/**
 * One page of the permission query; ask for the next pageOffset while $hasMore is true.
 */
final readonly class PermissionPage
{
    /**
     * @param list<Permission> $permissions
     */
    public function __construct(
        public array $permissions,
        public bool $hasMore,
    ) {}

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $permissions = [];

        foreach (is_array($data['permissions'] ?? null) ? $data['permissions'] : [] as $permission) {
            if (is_array($permission)) {
                $permissions[] = Permission::fromArray($permission);
            }
        }

        return new self($permissions, ($data['hasMore'] ?? false) === true);
    }
}
