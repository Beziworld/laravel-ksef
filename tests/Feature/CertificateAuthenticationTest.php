<?php

declare(strict_types=1);

use Beziworld\Ksef\Exceptions\AuthenticationException;
use Beziworld\Ksef\Exceptions\InvalidConfiguration;
use Beziworld\Ksef\Facades\Ksef;
use Beziworld\Ksef\KsefClient;
use Beziworld\Ksef\KsefConfig;
use Beziworld\Ksef\Support\AuthTokenRequest;
use Beziworld\Ksef\Tests\TestCase;
use Beziworld\Xades\Data\VerifyOptions;
use Beziworld\Xades\Verifier;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const CERT_API = 'https://api-test.ksef.mf.gov.pl/v2';

/**
 * Switches the client to XAdES authentication with the self-signed test certificate.
 *
 * @param array<string, mixed> $overrides
 */
function useCertificate(array $overrides = []): void
{
    config()->set('ksef.token', null);
    config()->set('ksef.certificate', $overrides + [
        'path' => TestCase::certificatePem(),
        'key' => TestCase::privateKeyPem(),
        'password' => null,
        'subject_identifier' => 'certificateSubject',
        'verify_chain' => false,
    ]);
    app()->forgetInstance(KsefConfig::class);
    app()->forgetInstance(KsefClient::class);
    Ksef::clearResolvedInstances();
}

/**
 * @return array<string, mixed>
 */
function xadesFakes(?Closure $onSignature = null): array
{
    return [
        CERT_API . '/auth/challenge' => Http::response(['challenge' => '20250625-CR-20F5EE4000-DA48AE4124-46', 'timestamp' => '2026-11-04T10:00:00Z', 'timestampMs' => 1793786400000, 'clientIp' => '127.0.0.1']),
        CERT_API . '/auth/xades-signature*' => function (Request $request) use ($onSignature) {
            if ($onSignature !== null) {
                $onSignature($request);
            }

            return Http::response(['referenceNumber' => '20261104-AU-2', 'authenticationToken' => ['token' => 'xades-auth-jwt', 'validUntil' => '2026-11-04T10:15:00Z']], 202);
        },
        CERT_API . '/auth/20261104-AU-2' => Http::response(['status' => ['code' => 200, 'description' => 'Uwierzytelnianie zakończone sukcesem']]),
        CERT_API . '/auth/token/redeem' => Http::response([
            'accessToken' => ['token' => 'xades-access', 'validUntil' => CarbonImmutable::now()->addMinutes(15)->toIso8601String()],
            'refreshToken' => ['token' => 'xades-refresh', 'validUntil' => CarbonImmutable::now()->addDays(7)->toIso8601String()],
        ]),
    ];
}

it('builds an AuthTokenRequest that matches the official schema', function (): void {
    $xml = Ksef::authTokenRequest('20250625-CR-20F5EE4000-DA48AE4124-46');

    $dom = new DOMDocument();
    $dom->loadXML($xml);

    // The official schema uses "\b" in its IP address patterns, which XML Schema regular
    // expressions do not support; those patterns are not used by a NIP context.
    $schema = str_replace('\b', '', (string) file_get_contents(__DIR__ . '/../Fixtures/schemat_auth_v2-0.xsd'));

    expect($dom->schemaValidateSource($schema))->toBeTrue()
        ->and($xml)->toContain('<Nip>' . TestCase::SELLER_NIP . '</Nip>')
        ->and(AuthTokenRequest::xml('20250625-CR-20F5EE4000-DA48AE4124-46', TestCase::SELLER_NIP, AuthTokenRequest::SUBJECT_FINGERPRINT))
        ->toContain('<SubjectIdentifierType>certificateFingerprint</SubjectIdentifierType>');
});

it('authenticates with a XAdES-signed AuthTokenRequest', function (): void {
    useCertificate();
    $body = null;

    Http::fake(xadesFakes(function (Request $request) use (&$body): void {
        $body = $request->body();
    }));

    expect(Ksef::accessToken())->toBe('xades-access');

    expect($body)->toContain('<Challenge>20250625-CR-20F5EE4000-DA48AE4124-46</Challenge>')
        ->and($body)->toContain('http://uri.etsi.org/01903/v1.3.2#');

    // The verifier throws on an invalid signature; a valid one covers the whole AuthTokenRequest.
    expect((new Verifier(new VerifyOptions()))->verify((string) $body)->coversWholeDocument)->toBeTrue();

    Http::assertSent(fn(Request $request): bool => $request->url() === CERT_API . '/auth/xades-signature'
        && $request->hasHeader('Content-Type', 'application/xml'));
    Http::assertSent(fn(Request $request): bool => $request->url() === CERT_API . '/auth/20261104-AU-2' && $request->hasHeader('Authorization', 'Bearer xades-auth-jwt'));
    Http::assertNotSent(fn(Request $request): bool => str_contains($request->url(), '/auth/ksef-token'));
});

it('asks KSeF to verify the certificate chain when configured', function (): void {
    useCertificate(['verify_chain' => true]);
    Http::fake(xadesFakes());

    Ksef::authenticate();

    Http::assertSent(fn(Request $request): bool => $request->url() === CERT_API . '/auth/xades-signature?verifyCertificateChain=true');
});

it('accepts an externally signed AuthTokenRequest', function (): void {
    Http::fake(xadesFakes());

    $tokens = Ksef::authenticateWithSignedRequest('<AuthTokenRequest>signed elsewhere</AuthTokenRequest>');

    expect($tokens->accessToken)->toBe('xades-access')
        ->and(Ksef::accessToken())->toBe('xades-access');
    Http::assertSent(fn(Request $request): bool => $request->body() === '<AuthTokenRequest>signed elsewhere</AuthTokenRequest>');
});

it('reports unreadable certificates and a missing certificate path', function (): void {
    useCertificate(['key' => 'not a key']);
    Http::fake(xadesFakes());

    expect(fn() => Ksef::authenticate())->toThrow(AuthenticationException::class, 'cannot sign');

    useCertificate(['path' => null]);
    expect(fn() => Ksef::authenticate())->toThrow(InvalidConfiguration::class, 'KSEF_TOKEN');

    config()->set('ksef.auth_method', 'certificate');
    app()->forgetInstance(KsefConfig::class);
    app()->forgetInstance(KsefClient::class);
    Ksef::clearResolvedInstances();
    expect(fn() => Ksef::authenticate())->toThrow(InvalidConfiguration::class, 'KSEF_CERTIFICATE_PATH');
});

it('chooses the authentication method from the configuration', function (): void {
    $token = KsefConfig::fromArray(['nip' => TestCase::SELLER_NIP, 'token' => 'abc', 'certificate' => ['path' => '/cert.p12']]);
    $certificate = KsefConfig::fromArray(['nip' => TestCase::SELLER_NIP, 'certificate' => ['path' => '/cert.p12', 'subject_identifier' => 'certificateFingerprint']]);
    $forced = KsefConfig::fromArray(['nip' => TestCase::SELLER_NIP, 'token' => 'abc', 'auth_method' => 'certificate', 'certificate' => ['path' => '/cert.p12']]);

    expect($token->usesCertificate())->toBeFalse()
        ->and($certificate->usesCertificate())->toBeTrue()
        ->and($certificate->subjectIdentifierType)->toBe('certificateFingerprint')
        ->and($forced->usesCertificate())->toBeTrue()
        ->and(fn() => KsefConfig::fromArray(['nip' => TestCase::SELLER_NIP, 'auth_method' => 'password']))->toThrow(InvalidConfiguration::class, 'password')
        ->and(fn() => KsefConfig::fromArray(['nip' => TestCase::SELLER_NIP, 'certificate' => ['subject_identifier' => 'name']]))->toThrow(InvalidConfiguration::class, 'name');
});
