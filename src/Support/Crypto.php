<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Support;

use Beziworld\Ksef\Exceptions\KsefException;
use phpseclib3\Crypt\RSA;
use phpseclib3\Crypt\RSA\PublicKey;
use phpseclib3\File\X509;

/**
 * Cryptography required by KSeF.
 *
 * KSeF requires RSAES-OAEP with SHA-256 and MGF1-SHA-256. PHP's
 * openssl_public_encrypt() only supports OAEP with SHA-1, which KSeF
 * rejects, so phpseclib is used for the RSA part.
 */
final class Crypto
{
    /**
     * Encrypts data with the public key of a KSeF certificate (Base64 DER or PEM).
     */
    public static function rsaEncrypt(string $certificate, #[\SensitiveParameter] string $data): string
    {
        $x509 = new X509();
        $decoded = str_contains($certificate, 'BEGIN CERTIFICATE') ? $certificate : base64_decode($certificate, true);

        if ($decoded === false || $x509->loadX509($decoded) === false) {
            throw new KsefException('The KSeF public key certificate cannot be read.');
        }

        $key = $x509->getPublicKey();

        if (! $key instanceof PublicKey) {
            throw new KsefException('The KSeF public key certificate does not contain an RSA key.');
        }

        $encrypted = $key->withPadding(RSA::ENCRYPTION_OAEP)->withHash('sha256')->withMGFHash('sha256')->encrypt($data);

        return is_string($encrypted) ? $encrypted : throw new KsefException('RSA encryption failed.');
    }

    /**
     * AES-256-CBC with PKCS#7 padding.
     */
    public static function aesEncrypt(#[\SensitiveParameter] string $data, #[\SensitiveParameter] string $key, string $iv): string
    {
        $encrypted = openssl_encrypt($data, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);

        return $encrypted !== false ? $encrypted : throw new KsefException('AES encryption failed.');
    }

    public static function aesDecrypt(string $data, #[\SensitiveParameter] string $key, string $iv): string
    {
        $decrypted = openssl_decrypt($data, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);

        return $decrypted !== false ? $decrypted : throw new KsefException('AES decryption failed.');
    }

    /**
     * Base64 of the SHA-256 digest, the hash format used by KSeF.
     */
    public static function sha256(string $data): string
    {
        return base64_encode(hash('sha256', $data, true));
    }

    public static function base64Url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
