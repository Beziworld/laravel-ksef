<?php

declare(strict_types=1);

use Beziworld\Ksef\Data\OfflineInvoice;
use Beziworld\Ksef\Enums\OfflineMode;
use Beziworld\Ksef\Exceptions\InvalidConfiguration;
use Beziworld\Ksef\Facades\Ksef;
use Beziworld\Ksef\KsefClient;
use Beziworld\Ksef\KsefConfig;
use Beziworld\Ksef\Support\Crypto;
use Beziworld\Ksef\Support\OfflineCertificate;
use Beziworld\Ksef\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use phpseclib3\Crypt\Common\PrivateKey;
use phpseclib3\Crypt\EC;
use phpseclib3\Crypt\RSA;
use phpseclib3\File\X509;

/**
 * Creates a self-signed certificate with the given serial number, as PEM.
 */
function offlineCertificatePem(PrivateKey $key, string $serialHex): string
{
    // A PKCS#1 v1.5 signed certificate with an rsaEncryption key, like the certificates KSeF issues.
    $key = $key instanceof RSA\PrivateKey ? $key->withPadding(RSA::SIGNATURE_PKCS1) : $key;
    $subject = new X509();
    $subject->setDNProp('id-at-commonName', 'KSeF offline');
    $subject->setPublicKey($key->getPublicKey());

    $issuer = new X509();
    $issuer->setPrivateKey($key);
    $issuer->setDN($subject->getDN());

    $signer = new X509();
    $signer->setSerialNumber($serialHex, 16);

    return $signer->saveX509((array) $signer->sign($issuer, $subject));
}

function useOfflineCertificate(string $certificate, ?string $key): void
{
    config()->set('ksef.offline_certificate', ['path' => $certificate, 'key' => $key, 'password' => null]);
    app()->forgetInstance(KsefConfig::class);
    app()->forgetInstance(KsefClient::class);
    Ksef::clearResolvedInstances();
}

it('signs the KOD II link with RSASSA-PSS as the KSeF documentation describes', function (): void {
    $key = RSA::createKey(2048);
    useOfflineCertificate(offlineCertificatePem($key, '01F20A5D352AE590'), $key->toString('PKCS8'));
    $xml = sampleInvoice()->toXml();

    $url = Ksef::certificateVerificationUrl($xml);
    $hash = Crypto::base64Url(hash('sha256', $xml, true));
    $prefix = 'https://qr-test.ksef.mf.gov.pl/certificate/Nip/' . TestCase::SELLER_NIP . '/' . TestCase::SELLER_NIP . '/01F20A5D352AE590/' . $hash;

    expect($url)->toStartWith($prefix . '/');

    $signature = (string) base64_decode(strtr(substr($url, strlen($prefix) + 1), '-_', '+/'), true);
    $public = $key->getPublicKey()->withPadding(RSA::SIGNATURE_PSS)->withHash('sha256')->withMGFHash('sha256')->withSaltLength(32);

    expect(substr($url, strlen($prefix) + 1))->toMatch('/^[A-Za-z0-9_-]+$/')
        ->and($public->verify(substr($prefix, strlen('https://')), $signature))->toBeTrue()
        ->and($public->verify($prefix, $signature))->toBeFalse();
});

it('signs the KOD II link with ECDSA P-256 in the IEEE P1363 format', function (): void {
    $key = EC::createKey('secp256r1');
    $certificate = OfflineCertificate::load(offlineCertificatePem($key, '0A1B2C3D4E5F6071'), $key->toString('PKCS8'));

    $url = Ksef::certificateVerificationUrl(sampleInvoice(), $certificate);
    $parts = explode('/', $url);
    $signature = (string) base64_decode(strtr((string) end($parts), '-_', '+/'), true);
    $signed = substr($url, strlen('https://'), strrpos($url, '/') - strlen('https://'));

    expect($certificate->serialNumber())->toBe('0A1B2C3D4E5F6071')
        ->and(strlen($signature))->toBe(64)
        ->and($key->getPublicKey()->withSignatureFormat('IEEE')->withHash('sha256')->verify($signed, $signature))->toBeTrue();
});

it('reads the offline certificate from a PKCS#12 bundle and rejects a foreign key', function (): void {
    $key = RSA::createKey(2048);
    $pem = offlineCertificatePem($key, '01F20A5D352AE590');
    $bundle = '';
    openssl_pkcs12_export($pem, $bundle, $key->toString('PKCS8'), 'secret');

    expect(OfflineCertificate::load($bundle, null, 'secret')->serialNumber())->toBe('01F20A5D352AE590')
        ->and(fn() => OfflineCertificate::load($bundle, null, 'wrong'))->toThrow(InvalidConfiguration::class, 'PKCS#12')
        ->and(fn() => OfflineCertificate::load($pem, RSA::createKey(2048)->toString('PKCS8')))->toThrow(InvalidConfiguration::class, 'does not belong')
        ->and(fn() => OfflineCertificate::load('not a certificate', 'not a key'))->toThrow(InvalidConfiguration::class, 'cannot be read');

    $path = tempnam(sys_get_temp_dir(), 'ksef');
    file_put_contents($path, $bundle);

    try {
        expect(OfflineCertificate::load($path, null, 'secret')->serialNumber())->toBe('01F20A5D352AE590');
    } finally {
        unlink($path);
    }
});

it('issues an offline invoice with both QR links and requires the offline certificate', function (): void {
    expect(fn() => Ksef::issueOffline(sampleInvoice()))->toThrow(InvalidConfiguration::class, 'KSEF_OFFLINE_CERTIFICATE_PATH');

    $key = RSA::createKey(2048);
    useOfflineCertificate(offlineCertificatePem($key, '01F20A5D352AE590'), $key->toString('PKCS8'));

    $offline = Ksef::issueOffline(sampleInvoice(), OfflineMode::Unavailability);

    expect($offline->mode)->toBe(OfflineMode::Unavailability)
        ->and($offline->hash)->toBe(Crypto::sha256($offline->xml))
        ->and($offline->sellerNip)->toBe(TestCase::SELLER_NIP)
        ->and($offline->issueDate->format('Y-m-d'))->toBe('2026-11-04')
        ->and($offline->verificationUrl)->toBe(Ksef::verificationUrl($offline->xml))
        ->and($offline->certificateUrl)->toContain('/certificate/Nip/' . TestCase::SELLER_NIP . '/')
        ->and(OfflineInvoice::LABEL_OFFLINE)->toBe('OFFLINE')
        ->and(OfflineInvoice::LABEL_CERTIFICATE)->toBe('CERTYFIKAT');
});

it('submits offline invoices and technical corrections with the offline flag', function (): void {
    $sent = [];

    Http::fake(authFakes() + [
        API . '/sessions/online' => Http::response(['referenceNumber' => '20261104-SO-2'], 201),
        API . '/sessions/online/20261104-SO-2/invoices' => function (Request $request) use (&$sent) {
            $sent[] = $request->data();

            return Http::response(['referenceNumber' => '20261104-EE-' . count($sent)], 202);
        },
        API . '/sessions/online/20261104-SO-2/close' => Http::response(null, 204),
        API . '/sessions/20261104-SO-2/invoices/*' => Http::response(['ksefNumber' => '5261040828-20261104-0100A0B0C0D0-AB', 'status' => ['code' => 200, 'description' => 'Sukces']]),
    ]);

    $xml = sampleInvoice()->toXml();

    expect(Ksef::sendOffline($xml)->ksefNumber)->toBe('5261040828-20261104-0100A0B0C0D0-AB');

    $session = Ksef::openSession();
    Ksef::sendInvoice($session, $xml);
    Ksef::sendInvoice($session, $xml, hashOfCorrectedInvoice: 'cmVqZWN0ZWQ=');

    expect($sent[0]['offlineMode'])->toBeTrue()
        ->and($sent[1])->not->toHaveKey('offlineMode')
        ->and($sent[1])->not->toHaveKey('hashOfCorrectedInvoice')
        ->and($sent[2]['offlineMode'])->toBeTrue()
        ->and($sent[2]['hashOfCorrectedInvoice'])->toBe('cmVqZWN0ZWQ=');
});
