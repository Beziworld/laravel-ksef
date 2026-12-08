<?php

declare(strict_types=1);

namespace Beziworld\Ksef;

use Beziworld\Ksef\Enums\Environment;
use Beziworld\Ksef\Exceptions\InvalidConfiguration;
use Beziworld\Ksef\Support\RetryPolicy;

/**
 * Validated, immutable view of the "ksef" configuration file.
 */
final readonly class KsefConfig
{
    public const string AUTH_TOKEN = 'token';

    public const string AUTH_CERTIFICATE = 'certificate';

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
        public ?string $authMethod = null,
        public ?string $certificatePath = null,
        public ?string $certificateKey = null,
        #[\SensitiveParameter]
        public ?string $certificatePassword = null,
        public string $subjectIdentifierType = 'certificateSubject',
        public bool $verifyCertificateChain = false,
        public ?string $offlineCertificatePath = null,
        public ?string $offlineCertificateKey = null,
        #[\SensitiveParameter]
        public ?string $offlineCertificatePassword = null,
        public int $retryAttempts = 3,
        public int $retrySleep = 200,
        public ?string $logChannel = null,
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
        /** @var array<string, mixed> $certificate */
        $certificate = is_array($config['certificate'] ?? null) ? $config['certificate'] : [];
        /** @var array<string, mixed> $retry */
        $retry = is_array($config['retry'] ?? null) ? $config['retry'] : [];
        /** @var array<string, mixed> $log */
        $log = is_array($config['log'] ?? null) ? $config['log'] : [];
        /** @var array<string, mixed> $offline */
        $offline = is_array($config['offline_certificate'] ?? null) ? $config['offline_certificate'] : [];
        $string = static fn(array $source, string $key): ?string => is_string($source[$key] ?? null) && trim($source[$key]) !== '' ? $source[$key] : null;

        $method = $string($config, 'auth_method');

        if ($method !== null && ! in_array(strtolower($method), [self::AUTH_TOKEN, self::AUTH_CERTIFICATE], true)) {
            throw InvalidConfiguration::invalid('auth_method', $method, 'use "token" or "certificate"');
        }

        $subject = $string($certificate, 'subject_identifier') ?? 'certificateSubject';

        if (! in_array($subject, ['certificateSubject', 'certificateFingerprint'], true)) {
            throw InvalidConfiguration::invalid('certificate.subject_identifier', $subject, 'use "certificateSubject" or "certificateFingerprint"');
        }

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
            authMethod: $method !== null ? strtolower($method) : null,
            certificatePath: $string($certificate, 'path'),
            certificateKey: $string($certificate, 'key'),
            certificatePassword: is_string($certificate['password'] ?? null) ? $certificate['password'] : null,
            subjectIdentifierType: $subject,
            verifyCertificateChain: filter_var($certificate['verify_chain'] ?? false, FILTER_VALIDATE_BOOLEAN),
            offlineCertificatePath: $string($offline, 'path'),
            offlineCertificateKey: $string($offline, 'key'),
            offlineCertificatePassword: is_string($offline['password'] ?? null) ? $offline['password'] : null,
            retryAttempts: is_numeric($retry['attempts'] ?? null) && (int) $retry['attempts'] >= 1 ? (int) $retry['attempts'] : 3,
            retrySleep: is_numeric($retry['sleep'] ?? null) && (int) $retry['sleep'] >= 1 ? (int) $retry['sleep'] : 200,
            logChannel: $string($log, 'channel'),
        );
    }

    public function retryPolicy(): RetryPolicy
    {
        return new RetryPolicy($this->retryAttempts, $this->retrySleep);
    }

    /**
     * Whether authentication uses a XAdES signature instead of the KSeF token.
     *
     * Without an explicit method the token wins when both are configured.
     */
    public function usesCertificate(): bool
    {
        return match ($this->authMethod) {
            self::AUTH_CERTIFICATE => true,
            self::AUTH_TOKEN => false,
            default => $this->token === null && $this->certificatePath !== null,
        };
    }
}
