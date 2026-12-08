<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Support;

use Beziworld\Ksef\Exceptions\InvalidConfiguration;
use Beziworld\Ksef\Exceptions\KsefException;
use phpseclib3\Crypt\EC;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Crypt\RSA;
use phpseclib3\File\X509;
use phpseclib3\Math\BigInteger;
use Throwable;

/**
 * KSeF certificate of the Offline type with its private key, used to sign the KOD II link.
 *
 * The link is signed with RSASSA-PSS (SHA-256, MGF1-SHA-256, 32-byte salt)
 * for RSA keys or with ECDSA P-256/SHA-256 in the IEEE P1363 (r||s) format
 * for EC keys. A certificate of the Authentication type must not be used.
 */
final class OfflineCertificate
{
    private function __construct(
        private readonly RSA\PrivateKey|EC\PrivateKey $key,
        private readonly string $serialNumber,
    ) {}

    /**
     * Loads a PKCS#12 bundle, or a PEM/DER certificate with a separate private key.
     *
     * Each value may be a file path or the key material itself.
     *
     * @throws InvalidConfiguration
     */
    public static function load(string $certificate, ?string $key = null, #[\SensitiveParameter] ?string $password = null): self
    {
        $certificate = self::read($certificate);

        if ($key === null) {
            $bundle = [];

            if (! openssl_pkcs12_read($certificate, $bundle, $password ?? '')) {
                while (openssl_error_string() !== false) {
                    // Drains the OpenSSL error queue so that later calls report their own errors.
                }

                throw InvalidConfiguration::certificate('the PKCS#12 bundle cannot be read (wrong password or unsupported algorithm)');
            }

            $certificate = is_string($bundle['cert'] ?? null) ? $bundle['cert'] : '';
            $key = is_string($bundle['pkey'] ?? null) ? $bundle['pkey'] : '';
            $password = null;
        } else {
            $key = self::read($key);
        }

        $x509 = new X509();

        try {
            $loaded = $x509->loadX509($certificate);
        } catch (Throwable) {
            // Malformed input may raise a ValueError from the base64 decoder instead of returning false.
            $loaded = false;
        }

        $serial = is_array($loaded) ? ($loaded['tbsCertificate']['serialNumber'] ?? null) : null;

        if (! $serial instanceof BigInteger) {
            throw InvalidConfiguration::certificate('the certificate cannot be read');
        }

        try {
            $private = PublicKeyLoader::loadPrivateKey($key, $password ?? '');
        } catch (Throwable) {
            throw InvalidConfiguration::certificate('the private key cannot be read');
        }

        if (! $private instanceof RSA\PrivateKey && ! $private instanceof EC\PrivateKey) {
            throw InvalidConfiguration::certificate('only RSA and EC private keys are supported');
        }

        $public = $x509->getPublicKey();

        if ($public === false || $public->toString('PKCS8') !== $private->getPublicKey()->toString('PKCS8')) {
            throw InvalidConfiguration::certificate('the private key does not belong to the certificate');
        }

        return new self($private, strtoupper(bin2hex($serial->toBytes(true))));
    }

    /**
     * Serial number as uppercase hexadecimal, the form used in the KOD II link.
     */
    public function serialNumber(): string
    {
        return $this->serialNumber;
    }

    /**
     * Signs the link text (the URL without "https://") and returns the raw signature.
     */
    public function sign(string $data): string
    {
        $signature = $this->key instanceof RSA\PrivateKey
            ? $this->key->withPadding(RSA::SIGNATURE_PSS)->withHash('sha256')->withMGFHash('sha256')->withSaltLength(32)->sign($data)
            : $this->key->withSignatureFormat('IEEE')->withHash('sha256')->sign($data);

        return is_string($signature) && $signature !== '' ? $signature : throw new KsefException('The KOD II link could not be signed.');
    }

    private static function read(string $value): string
    {
        $trimmed = trim($value);

        if ($trimmed !== '' && ! str_contains($trimmed, '-----BEGIN') && strlen($trimmed) < 4096 && ! str_contains($trimmed, "\n") && is_file($trimmed)) {
            $content = file_get_contents($trimmed);

            return is_string($content) && $content !== '' ? $content : throw InvalidConfiguration::certificate('the file ' . $trimmed . ' is empty or unreadable');
        }

        return $value;
    }
}
