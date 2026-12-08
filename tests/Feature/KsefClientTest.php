<?php

declare(strict_types=1);

use Beziworld\Ksef\Data\SubmittedInvoice;
use Beziworld\Ksef\Exceptions\ApiException;
use Beziworld\Ksef\Exceptions\AuthenticationException;
use Beziworld\Ksef\Exceptions\InvalidConfiguration;
use Beziworld\Ksef\Fa3\Address;
use Beziworld\Ksef\Fa3\Invoice;
use Beziworld\Ksef\Fa3\Line;
use Beziworld\Ksef\Fa3\Party;
use Beziworld\Ksef\Fa3\VatRate;
use Beziworld\Ksef\Facades\Ksef;
use Beziworld\Ksef\KsefClient;
use Beziworld\Ksef\KsefConfig;
use Beziworld\Ksef\Support\Crypto;
use Beziworld\Ksef\Tests\TestCase;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use phpseclib3\Crypt\RSA;

const API = 'https://api-test.ksef.mf.gov.pl/v2';

/**
 * Decrypts data the client encrypted with the faked KSeF certificate.
 */
function rsaDecrypt(string $base64): string
{
    $plain = TestCase::privateKey()->withPadding(RSA::ENCRYPTION_OAEP)->withHash('sha256')->withMGFHash('sha256')->decrypt((string) base64_decode($base64, true));

    return is_string($plain) ? $plain : '';
}

/**
 * @return array<string, mixed>
 */
function authFakes(int $authStatus = 200): array
{
    $certificate = [
        'certificate' => TestCase::certificate(),
        'publicKeyId' => 'key-1',
        'validFrom' => '2025-01-01T00:00:00Z',
        'validTo' => '2030-01-01T00:00:00Z',
        'usage' => ['KsefTokenEncryption', 'SymmetricKeyEncryption'],
    ];

    return [
        API . '/auth/challenge' => Http::response(['challenge' => '20261104-CR-ABC', 'timestamp' => '2026-11-04T10:00:00Z', 'timestampMs' => 1793786400000]),
        API . '/security/public-key-certificates' => Http::response([
            ['certificate' => 'expired', 'validFrom' => '2020-01-01T00:00:00Z', 'validTo' => '2021-01-01T00:00:00Z', 'usage' => ['KsefTokenEncryption']],
            $certificate,
        ]),
        API . '/auth/ksef-token' => Http::response(['referenceNumber' => '20261104-AU-1', 'authenticationToken' => ['token' => 'auth-jwt', 'validUntil' => '2026-11-04T10:15:00Z']], 202),
        API . '/auth/20261104-AU-1' => Http::sequence()
            ->push(['status' => ['code' => 100, 'description' => 'Trwa uwierzytelnianie']])
            ->whenEmpty(Http::response(['status' => ['code' => $authStatus, 'description' => $authStatus === 200 ? 'OK' : 'Nieprawidłowy token', 'details' => ['Token unieważniony']]])),
        API . '/auth/token/redeem' => Http::response([
            'accessToken' => ['token' => 'access-jwt', 'validUntil' => CarbonImmutable::now()->addMinutes(15)->toIso8601String()],
            'refreshToken' => ['token' => 'refresh-jwt', 'validUntil' => CarbonImmutable::now()->addDays(7)->toIso8601String()],
        ]),
    ];
}

function sampleInvoice(): Invoice
{
    return Invoice::make('FV/1/11/2026')
        ->issuedAt('2026-11-04')
        ->seller(Party::company(TestCase::SELLER_NIP, 'Seller sp. z o.o.', new Address('ul. Kwiatowa 1', '00-001 Warszawa')))
        ->buyer(Party::company('1234563218', 'Buyer', new Address('ul. Polna 1')))
        ->addLine(new Line('Usługa', 1, 100.0, VatRate::Rate23));
}

it('authenticates with an encrypted KSeF token and caches the tokens', function (): void {
    Http::fake(authFakes());

    expect(Ksef::accessToken())->toBe('access-jwt')
        ->and(app(KsefClient::class)->accessToken())->toBe('access-jwt');

    Http::assertSent(function (Request $request): bool {
        if ($request->url() !== API . '/auth/ksef-token') {
            return false;
        }

        return $request['challenge'] === '20261104-CR-ABC'
            && $request['contextIdentifier'] === ['type' => 'Nip', 'value' => TestCase::SELLER_NIP]
            && $request['publicKeyId'] === 'key-1'
            && rsaDecrypt((string) $request['encryptedToken']) === TestCase::TOKEN . '|1793786400000';
    });
    Http::assertSent(fn(Request $request): bool => $request->url() === API . '/auth/token/redeem' && $request->hasHeader('Authorization', 'Bearer auth-jwt'));
    Http::assertSentCount(6);

    // A new client instance reads the tokens from the cache instead of authenticating again.
    $fresh = new KsefClient(app(KsefConfig::class), app(Illuminate\Http\Client\Factory::class), app('cache'));
    expect($fresh->accessToken())->toBe('access-jwt');
    Http::assertSentCount(6);
});

it('refreshes an expired access token with the refresh token', function (): void {
    cache()->put('ksef:test:' . TestCase::SELLER_NIP . ':' . substr(hash('sha256', TestCase::TOKEN), 0, 16) . ':tokens', [
        'accessToken' => ['token' => 'old', 'validUntil' => CarbonImmutable::now()->subMinute()->toIso8601String()],
        'refreshToken' => ['token' => 'refresh-jwt', 'validUntil' => CarbonImmutable::now()->addDay()->toIso8601String()],
    ], 3600);

    Http::fake([API . '/auth/token/refresh' => Http::response(['accessToken' => ['token' => 'renewed', 'validUntil' => CarbonImmutable::now()->addMinutes(15)->toIso8601String()]])]);

    expect(Ksef::accessToken())->toBe('renewed');
    Http::assertSent(fn(Request $request): bool => $request->hasHeader('Authorization', 'Bearer refresh-jwt'));
    Http::assertSentCount(1);
});

it('falls back to full authentication when the refresh token is rejected', function (): void {
    cache()->put('ksef:test:' . TestCase::SELLER_NIP . ':' . substr(hash('sha256', TestCase::TOKEN), 0, 16) . ':tokens', [
        'accessToken' => ['token' => 'old', 'validUntil' => CarbonImmutable::now()->subMinute()->toIso8601String()],
        'refreshToken' => ['token' => 'revoked', 'validUntil' => CarbonImmutable::now()->addDay()->toIso8601String()],
    ], 3600);

    Http::fake([API . '/auth/token/refresh' => Http::response(['title' => 'Unauthorized'], 401)] + authFakes());

    expect(Ksef::accessToken())->toBe('access-jwt');
});

it('reports a failed authentication with the KSeF reason', function (): void {
    Http::fake(authFakes(450));

    expect(fn() => Ksef::accessToken())->toThrow(AuthenticationException::class, 'Nieprawidłowy token (Token unieważniony)');
});

it('gives up when authentication does not finish in time', function (): void {
    config()->set('ksef.polling.attempts', 1);
    app()->forgetInstance(KsefConfig::class);
    app()->forgetInstance(KsefClient::class);
    Ksef::clearResolvedInstances();
    Http::fake(authFakes());

    expect(fn() => Ksef::accessToken())->toThrow(AuthenticationException::class, 'still in progress');
});

it('requires a KSeF token to authenticate', function (): void {
    config()->set('ksef.token', null);
    app()->forgetInstance(KsefConfig::class);
    app()->forgetInstance(KsefClient::class);
    Ksef::clearResolvedInstances();

    expect(fn() => Ksef::authenticate())->toThrow(InvalidConfiguration::class, 'KSEF_TOKEN');
});

it('fails without a certificate for the required usage', function (): void {
    Http::fake([API . '/security/public-key-certificates' => Http::response([])]);

    expect(fn() => Ksef::certificate(KsefClient::USAGE_SYMMETRIC_KEY))->toThrow(AuthenticationException::class, 'SymmetricKeyEncryption');
});

it('sends an invoice in an encrypted session and returns the KSeF number', function (): void {
    $captured = [];

    Http::fake(authFakes() + [
        API . '/sessions/online' => function (Request $request) use (&$captured) {
            $captured['session'] = $request->data();

            return Http::response(['referenceNumber' => '20261104-SO-1', 'validUntil' => '2026-11-04T22:00:00Z'], 201);
        },
        API . '/sessions/online/20261104-SO-1/invoices' => function (Request $request) use (&$captured) {
            $captured['invoice'] = $request->data();

            return Http::response(['referenceNumber' => '20261104-EE-1'], 202);
        },
        API . '/sessions/online/20261104-SO-1/close' => Http::response(null, 204),
        API . '/sessions/20261104-SO-1/invoices/20261104-EE-1' => Http::sequence()
            ->push(['status' => ['code' => 150, 'description' => 'Trwa przetwarzanie']])
            ->push([
                'invoiceNumber' => 'FV/1/11/2026',
                'ksefNumber' => '5261040828-20261104-0100A0B0C0D0-AB',
                'acquisitionDate' => '2026-11-04T10:00:05+01:00',
                'upoDownloadUrl' => 'https://example.test/upo',
                'status' => ['code' => 200, 'description' => 'Sukces'],
            ]),
    ]);

    $invoice = sampleInvoice();
    $status = Ksef::send($invoice);

    expect($status->isAccepted())->toBeTrue()
        ->and($status->isRejected())->toBeFalse()
        ->and($status->ksefNumber)->toBe('5261040828-20261104-0100A0B0C0D0-AB')
        ->and($status->acquisitionDate?->format('Y-m-d'))->toBe('2026-11-04');

    expect($captured['session']['formCode'])->toBe(['systemCode' => 'FA (3)', 'schemaVersion' => '1-0E', 'value' => 'FA'])
        ->and($captured['session']['encryption']['publicKeyId'])->toBe('key-1');

    $key = rsaDecrypt($captured['session']['encryption']['encryptedSymmetricKey']);
    $iv = (string) base64_decode($captured['session']['encryption']['initializationVector'], true);
    $encrypted = (string) base64_decode($captured['invoice']['encryptedInvoiceContent'], true);
    $xml = Crypto::aesDecrypt($encrypted, $key, $iv);

    expect(strlen($key))->toBe(32)
        ->and($xml)->toContain('<P_2>FV/1/11/2026</P_2>')
        ->and($captured['invoice']['invoiceHash'])->toBe(Crypto::sha256($xml))
        ->and($captured['invoice']['invoiceSize'])->toBe(strlen($xml))
        ->and($captured['invoice']['encryptedInvoiceHash'])->toBe(Crypto::sha256($encrypted))
        ->and($captured['invoice']['encryptedInvoiceSize'])->toBe(strlen($encrypted));

    Invoice::validateXml($xml);

    Http::assertSent(fn(Request $request): bool => str_starts_with($request->url(), API . '/sessions/') && $request->hasHeader('Authorization', 'Bearer access-jwt'));
});

it('closes the session even when sending fails', function (): void {
    Http::fake(authFakes() + [
        API . '/sessions/online' => Http::response(['referenceNumber' => 'S1'], 201),
        API . '/sessions/online/S1/invoices' => Http::response([
            'exception' => ['exceptionDetailList' => [['exceptionCode' => 21405, 'exceptionDescription' => 'Błąd walidacji danych wejściowych.', 'details' => ['invoiceHash']]]],
        ], 400),
        API . '/sessions/online/S1/close' => Http::response(null, 204),
    ]);

    try {
        Ksef::send(sampleInvoice()->toXml());
        $this->fail('Expected an exception.');
    } catch (ApiException $exception) {
        expect($exception->exceptionCode())->toBe(21405)
            ->and($exception->httpStatus())->toBe(400)
            ->and($exception->getMessage())->toBe('KSeF error 21405: Błąd walidacji danych wejściowych. (invoiceHash)');
    }

    Http::assertSent(fn(Request $request): bool => $request->url() === API . '/sessions/online/S1/close');
});

it('reports rejected invoices and times out on endless processing', function (): void {
    Http::fake(authFakes() + [
        API . '/sessions/S1/invoices/E1' => Http::response(['status' => ['code' => 450, 'description' => 'Błąd weryfikacji semantyki', 'details' => ['P_15']]]),
        API . '/sessions/S1/invoices/E2' => Http::response(['status' => ['code' => 150]]),
        API . '/sessions/S1/invoices/E3' => Http::response(['status' => ['code' => 440, 'description' => 'Duplikat']]),
    ]);

    $rejected = Ksef::waitForInvoice(new SubmittedInvoice('S1', 'E1'));

    expect($rejected->isRejected())->toBeTrue()
        ->and($rejected->details)->toBe(['P_15'])
        ->and(Ksef::invoiceStatus(new SubmittedInvoice('S1', 'E3'))->isDuplicate())->toBeTrue()
        ->and(fn() => Ksef::waitForInvoice(new SubmittedInvoice('S1', 'E2')))->toThrow(ApiException::class, 'still processing');
});

it('downloads the UPO, the invoice XML and the session status', function (): void {
    Http::fake(authFakes() + [
        API . '/sessions/S1/invoices/E1/upo' => Http::response('<Potwierdzenie/>', 200, ['Content-Type' => 'application/xml']),
        API . '/invoices/ksef/*' => Http::response('<Faktura/>', 200, ['Content-Type' => 'application/xml']),
        API . '/sessions/S1' => Http::response(['status' => ['code' => 200], 'invoiceCount' => 1]),
    ]);

    expect(Ksef::upo(new SubmittedInvoice('S1', 'E1')))->toBe('<Potwierdzenie/>')
        ->and(Ksef::invoice('5261040828-20261104-0100A0B0C0D0-AB'))->toBe('<Faktura/>')
        ->and(Ksef::sessionStatus('S1')['invoiceCount'])->toBe(1);

    Http::assertSent(fn(Request $request): bool => $request->url() === API . '/invoices/ksef/5261040828-20261104-0100A0B0C0D0-AB' && $request->hasHeader('Accept', 'application/xml'));
});

it('queries invoice metadata', function (): void {
    Http::fake(authFakes() + [
        API . '/invoices/query/metadata*' => Http::response([
            'hasMore' => true,
            'isTruncated' => false,
            'invoices' => [[
                'ksefNumber' => '1234563218-20261104-0100A0B0C0D0-AB',
                'invoiceNumber' => 'FV/77/2026',
                'issueDate' => '2026-11-04',
                'invoicingDate' => '2026-11-04T10:00:00+01:00',
                'seller' => ['nip' => '1234563218', 'name' => 'Dostawca'],
                'buyer' => ['identifier' => ['type' => 'Nip', 'value' => TestCase::SELLER_NIP], 'name' => 'My'],
                'netAmount' => 100,
                'vatAmount' => 23,
                'grossAmount' => 123,
                'currency' => 'PLN',
                'invoiceType' => 'Vat',
            ], 'invalid'],
        ]),
    ]);

    $page = Ksef::queryInvoices('Subject2', '2026-11-01', '2026-11-30', pageSize: 500);

    expect($page->hasMore)->toBeTrue()
        ->and($page->invoices)->toHaveCount(1)
        ->and($page->invoices[0]->sellerName)->toBe('Dostawca')
        ->and($page->invoices[0]->buyerIdentifier)->toBe(TestCase::SELLER_NIP)
        ->and($page->invoices[0]->grossAmount)->toBe(123.0)
        ->and($page->invoices[0]->issueDate?->format('Y-m-d'))->toBe('2026-11-04');

    Http::assertSent(fn(Request $request): bool => str_contains($request->url(), 'pageSize=250')
        && $request['subjectType'] === 'Subject2'
        && $request['dateRange']['dateType'] === 'Invoicing');
});

it('repeats a request once after HTTP 401 with fresh tokens', function (): void {
    Http::fake(authFakes() + [
        API . '/sessions/S1' => Http::sequence()
            ->push(['title' => 'Unauthorized'], 401)
            ->push(['status' => ['code' => 170]]),
    ]);

    expect(Ksef::sessionStatus('S1')['status'])->toBe(['code' => 170]);
    Http::assertSentCount(12);
});

it('parses problem details, rate limits and connection errors', function (): void {
    Http::fake([
        API . '/auth/challenge' => Http::response(['title' => 'Too Many Requests', 'detail' => 'Limit żądań przekroczony.'], 429, ['Retry-After' => '30']),
    ]);

    try {
        Ksef::authenticate();
        $this->fail('Expected an exception.');
    } catch (ApiException $exception) {
        expect($exception->isRateLimited())->toBeTrue()
            ->and($exception->retryAfter())->toBe(30)
            ->and($exception->getMessage())->toBe('KSeF error: Limit żądań przekroczony.');
    }

    Http::fake(fn() => throw new ConnectionException('timeout'));

    expect(fn() => Ksef::certificate(KsefClient::USAGE_TOKEN))->toThrow(ApiException::class, 'Could not connect to KSeF: timeout');
});

it('builds the KOD I verification link for the QR code', function (): void {
    $invoice = sampleInvoice()->createdAt('2026-11-04T10:00:00Z');
    $xml = $invoice->toXml('Laravel KSeF');
    $expected = 'https://qr-test.ksef.mf.gov.pl/invoice/5261040828/04-11-2026/' . rtrim(strtr(base64_encode(hash('sha256', $xml, true)), '+/', '-_'), '=');

    expect(Ksef::verificationUrl($xml))->toBe($expected)
        ->and(Ksef::verificationUrl($invoice))->toBe($expected)
        ->and(fn() => Ksef::verificationUrl('not xml'))->toThrow(Beziworld\Ksef\Exceptions\KsefException::class, 'cannot be parsed')
        ->and(fn() => Ksef::verificationUrl('<a/>'))->toThrow(Beziworld\Ksef\Exceptions\KsefException::class, 'no seller NIP');
});

it('forgets the cached tokens', function (): void {
    Http::fake(authFakes());
    Ksef::accessToken();
    Ksef::forgetTokens();

    expect(cache()->get('ksef:test:' . TestCase::SELLER_NIP . ':' . substr(hash('sha256', TestCase::TOKEN), 0, 16) . ':tokens'))->toBeNull()
        ->and(Ksef::accessToken())->toBe('access-jwt');
    Http::assertSentCount(10);
});

it('downloads an invoice as a parsed FA(3) document', function (): void {
    $xml = sampleInvoice()->toXml();

    Http::fake(authFakes() + [
        API . '/invoices/ksef/5261040828-20261104-0100A0B0C0D0-AB' => Http::response($xml, 200, ['Content-Type' => 'application/xml']),
    ]);

    $document = Ksef::invoiceDocument('5261040828-20261104-0100A0B0C0D0-AB');

    expect($document->ksefNumber)->toBe('5261040828-20261104-0100A0B0C0D0-AB')
        ->and($document->number)->toBe('FV/1/11/2026')
        ->and($document->seller->identifier)->toBe(TestCase::SELLER_NIP)
        ->and($document->grossTotal)->toBe(123.0)
        ->and($document->xml)->toBe($xml);
});
