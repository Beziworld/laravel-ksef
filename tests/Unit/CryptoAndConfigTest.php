<?php

declare(strict_types=1);

use Beziworld\Ksef\Enums\Environment;
use Beziworld\Ksef\Exceptions\InvalidConfiguration;
use Beziworld\Ksef\Exceptions\KsefException;
use Beziworld\Ksef\KsefConfig;
use Beziworld\Ksef\Support\Crypto;
use Beziworld\Ksef\Tests\TestCase;
use phpseclib3\Crypt\RSA;

it('encrypts with RSA-OAEP SHA-256 so that the matching private key decrypts it', function (): void {
    $encrypted = Crypto::rsaEncrypt(TestCase::certificate(), 'secret|1730714400000');

    $decrypted = TestCase::privateKey()->withPadding(RSA::ENCRYPTION_OAEP)->withHash('sha256')->withMGFHash('sha256')->decrypt($encrypted);

    expect($decrypted)->toBe('secret|1730714400000')
        ->and(strlen($encrypted))->toBe(256);
});

it('accepts PEM certificates and rejects garbage', function (): void {
    $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split(TestCase::certificate(), 64, "\n") . "-----END CERTIFICATE-----\n";

    expect(strlen(Crypto::rsaEncrypt($pem, 'x')))->toBe(256)
        ->and(fn() => Crypto::rsaEncrypt('not a certificate', 'x'))->toThrow(KsefException::class);
});

it('round-trips AES-256-CBC and computes KSeF hashes', function (): void {
    $key = random_bytes(32);
    $iv = random_bytes(16);
    $encrypted = Crypto::aesEncrypt('<Faktura/>', $key, $iv);

    expect(Crypto::aesDecrypt($encrypted, $key, $iv))->toBe('<Faktura/>')
        ->and(strlen($encrypted) % 16)->toBe(0)
        ->and(Crypto::sha256('abc'))->toBe('ungWv48Bz+pBQUDeXa4iI7ADYaOWF3qctBD/YfIAFa0=')
        ->and(Crypto::base64Url("\xfb\xff\xfe"))->toBe('-__-');
});

it('reads the configuration with defaults', function (): void {
    $config = KsefConfig::fromArray(['environment' => 'PRODUCTION', 'nip' => '526-104-08-28', 'token' => ' abc ', 'polling' => ['attempts' => 0]]);

    expect($config->environment)->toBe(Environment::Production)
        ->and($config->nip)->toBe('5261040828')
        ->and($config->token)->toBe('abc')
        ->and($config->pollAttempts)->toBe(1)
        ->and($config->timeout)->toBe(60)
        ->and($config->environment->apiUrl())->toBe('https://api.ksef.mf.gov.pl/v2')
        ->and($config->environment->qrUrl())->toBe('https://qr.ksef.mf.gov.pl')
        ->and(Environment::Demo->apiUrl())->toBe('https://api-demo.ksef.mf.gov.pl/v2')
        ->and(Environment::Test->qrUrl())->toBe('https://qr-test.ksef.mf.gov.pl');
});

it('rejects a missing NIP and an unknown environment', function (): void {
    expect(fn() => KsefConfig::fromArray(['nip' => '123']))->toThrow(InvalidConfiguration::class, 'KSEF_NIP')
        ->and(fn() => KsefConfig::fromArray(['environment' => 'staging', 'nip' => '5261040828']))->toThrow(InvalidConfiguration::class, 'staging');
});
