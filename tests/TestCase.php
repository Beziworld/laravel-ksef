<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Tests;

use Beziworld\Ksef\KsefServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use phpseclib3\Crypt\RSA;
use phpseclib3\Crypt\RSA\PrivateKey;
use phpseclib3\File\X509;

abstract class TestCase extends Orchestra
{
    public const string SELLER_NIP = '5261040828';

    public const string TOKEN = '20251104-EC-0000000000-0000000000-00|nip-5261040828|abcdef';

    private static ?PrivateKey $key = null;

    private static ?string $certificate = null;

    protected function getPackageProviders($app): array
    {
        return [KsefServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('ksef.environment', 'test');
        $app['config']->set('ksef.nip', self::SELLER_NIP);
        $app['config']->set('ksef.token', self::TOKEN);
        $app['config']->set('ksef.polling.interval_ms', 0);
    }

    /**
     * Private key matching the certificate returned by the faked KSeF.
     */
    public static function privateKey(): PrivateKey
    {
        self::certificate();

        return self::$key ?? throw new \LogicException('No test key.');
    }

    public static function certificatePem(): string
    {
        return "-----BEGIN CERTIFICATE-----\n" . chunk_split(self::certificate(), 64, "\n") . "-----END CERTIFICATE-----\n";
    }

    public static function privateKeyPem(): string
    {
        return self::privateKey()->toString('PKCS8');
    }

    /**
     * Self-signed certificate (Base64 DER) standing in for the KSeF public key certificates.
     */
    public static function certificate(): string
    {
        if (self::$certificate !== null) {
            return self::$certificate;
        }

        $key = RSA::createKey(2048);
        \assert($key instanceof PrivateKey);

        $subject = new X509();
        $subject->setDNProp('id-at-commonName', 'KSeF test');
        $subject->setPublicKey($key->getPublicKey());

        $issuer = new X509();
        $issuer->setPrivateKey($key);
        $issuer->setDN($subject->getDN());

        $signer = new X509();
        $signed = $signer->sign($issuer, $subject);
        $pem = $signer->saveX509(\is_array($signed) ? $signed : []);

        self::$key = $key;

        return self::$certificate = trim(str_replace(['-----BEGIN CERTIFICATE-----', '-----END CERTIFICATE-----', "\r", "\n"], '', $pem));
    }
}
