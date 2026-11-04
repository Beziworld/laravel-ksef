<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Data;

use Carbon\CarbonImmutable;

/**
 * Access and refresh tokens obtained by redeeming a KSeF authentication.
 */
final readonly class AccessTokens
{
    public function __construct(
        #[\SensitiveParameter]
        public string $accessToken,
        public CarbonImmutable $accessValidUntil,
        #[\SensitiveParameter]
        public ?string $refreshToken,
        public ?CarbonImmutable $refreshValidUntil,
    ) {}

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data, ?self $previous = null): self
    {
        $access = is_array($data['accessToken'] ?? null) ? $data['accessToken'] : [];
        $refresh = is_array($data['refreshToken'] ?? null) ? $data['refreshToken'] : [];

        return new self(
            accessToken: is_string($access['token'] ?? null) ? $access['token'] : '',
            accessValidUntil: is_string($access['validUntil'] ?? null) ? CarbonImmutable::parse($access['validUntil']) : CarbonImmutable::now()->addMinutes(15),
            refreshToken: is_string($refresh['token'] ?? null) ? $refresh['token'] : $previous?->refreshToken,
            refreshValidUntil: is_string($refresh['validUntil'] ?? null) ? CarbonImmutable::parse($refresh['validUntil']) : $previous?->refreshValidUntil,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'accessToken' => ['token' => $this->accessToken, 'validUntil' => $this->accessValidUntil->toIso8601String()],
            'refreshToken' => $this->refreshToken !== null
                ? ['token' => $this->refreshToken, 'validUntil' => $this->refreshValidUntil?->toIso8601String()]
                : null,
        ];
    }

    /**
     * Whether the access token is still usable, with a safety margin for clock skew and latency.
     */
    public function accessValid(int $marginSeconds = 60): bool
    {
        return $this->accessToken !== '' && $this->accessValidUntil->isAfter(CarbonImmutable::now()->addSeconds($marginSeconds));
    }

    public function refreshValid(int $marginSeconds = 60): bool
    {
        return $this->refreshToken !== null
            && ($this->refreshValidUntil === null || $this->refreshValidUntil->isAfter(CarbonImmutable::now()->addSeconds($marginSeconds)));
    }
}
