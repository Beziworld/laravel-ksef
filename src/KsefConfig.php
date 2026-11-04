<?php

declare(strict_types=1);

namespace Beziworld\Ksef;

use Beziworld\Ksef\Enums\Environment;
use Beziworld\Ksef\Exceptions\InvalidConfiguration;

/**
 * Validated, immutable view of the "ksef" configuration file.
 */
final readonly class KsefConfig
{
    public function __construct(
        public Environment $environment,
        public string $nip,
        #[\SensitiveParameter]
        public ?string $token = null,
        public string $systemInfo = 'Laravel KSeF',
        public int $timeout = 60,
        public ?string $cacheStore = null,
        public string $cachePrefix = 'ksef',
        public int $pollAttempts = 30,
        public int $pollIntervalMs = 1000,
    ) {}

    /**
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        $environment = Environment::tryFrom(is_string($config['environment'] ?? null) ? strtolower($config['environment']) : 'test')
            ?? throw InvalidConfiguration::unknownEnvironment((string) (is_scalar($config['environment'] ?? null) ? $config['environment'] : ''));
        $nip = preg_replace('/\D/', '', is_scalar($config['nip'] ?? null) ? (string) $config['nip'] : '') ?? '';
        /** @var array<string, mixed> $cache */
        $cache = is_array($config['cache'] ?? null) ? $config['cache'] : [];
        /** @var array<string, mixed> $polling */
        $polling = is_array($config['polling'] ?? null) ? $config['polling'] : [];

        return new self(
            environment: $environment,
            nip: strlen($nip) === 10 ? $nip : throw InvalidConfiguration::missing('nip', 'KSEF_NIP'),
            token: is_string($config['token'] ?? null) && trim($config['token']) !== '' ? trim($config['token']) : null,
            systemInfo: is_string($config['system_info'] ?? null) && $config['system_info'] !== '' ? $config['system_info'] : 'Laravel KSeF',
            timeout: is_numeric($config['timeout'] ?? null) && (int) $config['timeout'] > 0 ? (int) $config['timeout'] : 60,
            cacheStore: is_string($cache['store'] ?? null) && $cache['store'] !== '' ? $cache['store'] : null,
            cachePrefix: is_string($cache['prefix'] ?? null) && $cache['prefix'] !== '' ? $cache['prefix'] : 'ksef',
            pollAttempts: is_numeric($polling['attempts'] ?? null) ? max(1, (int) $polling['attempts']) : 30,
            pollIntervalMs: is_numeric($polling['interval_ms'] ?? null) ? max(0, (int) $polling['interval_ms']) : 1000,
        );
    }
}
