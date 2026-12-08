<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Support;

use Beziworld\Ksef\Exceptions\AuthenticationException;
use Beziworld\Ksef\Exceptions\InvalidConfiguration;
use Beziworld\Xades\Exceptions\XadesException;
use Beziworld\Xades\Signer;
use Beziworld\Xades\XadesConfig;

/**
 * Signs the AuthTokenRequest with XAdES-BES through the optional beziworld/laravel-xades package.
 *
 * The certificate is a qualified certificate (personal or company seal) or a
 * KSeF certificate of the Authentication type, given as a PKCS#12 bundle or
 * as a PEM certificate with a separate PEM private key. The signature is
 * enveloped, uses RSA or ECDSA with SHA-256 and exclusive canonicalisation,
 * all of which KSeF accepts.
 */
final class XadesSigner
{
    /**
     * @param string $certificate Path to a PKCS#12 bundle, or to a PEM certificate when $key is given.
     * @param string|null $key Path to the PEM private key matching a PEM certificate.
     * @param string|null $password Password of the PKCS#12 bundle or passphrase of the PEM key.
     */
    public function __construct(
        private readonly string $certificate,
        private readonly ?string $key = null,
        #[\SensitiveParameter]
        private readonly ?string $password = null,
    ) {}

    public static function available(): bool
    {
        return class_exists(Signer::class);
    }

    /**
     * @throws InvalidConfiguration When beziworld/laravel-xades is not installed.
     * @throws AuthenticationException When the certificate cannot be read or the document cannot be signed.
     */
    public function sign(string $xml): string
    {
        if (! self::available()) {
            throw InvalidConfiguration::xadesMissing();
        }

        $entry = $this->key !== null
            ? ['certificate' => $this->certificate, 'key' => $this->key, 'passphrase' => $this->password]
            : ['pkcs12' => $this->certificate, 'password' => $this->password ?? ''];

        try {
            return (new Signer(XadesConfig::credentialsFrom($entry, 'ksef')))->signEnveloped($xml);
        } catch (XadesException $exception) {
            throw AuthenticationException::signing($exception);
        }
    }
}
