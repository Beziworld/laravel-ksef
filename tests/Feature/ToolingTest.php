<?php

declare(strict_types=1);

use Beziworld\Ksef\Exceptions\ApiException;
use Beziworld\Ksef\Facades\Ksef;
use Beziworld\Ksef\KsefClient;
use Beziworld\Ksef\KsefConfig;
use Beziworld\Ksef\Support\HttpLogger;
use Beziworld\Ksef\Support\RetryPolicy;
use Beziworld\Ksef\Testing\KsefFake;
use Beziworld\Ksef\Tests\TestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\AssertionFailedError;

const KSEF_NUMBER = '5261040828-20261104-0100A0B0C0D0-AB';

beforeEach(function (): void {
    config()->set('ksef.retry.sleep', 1);
});

/**
 * Rebuilds the client after a configuration change.
 */
function refreshKsef(): void
{
    app()->forgetInstance(KsefConfig::class);
    app()->forgetInstance(KsefClient::class);
    Ksef::clearResolvedInstances();
}

it('retries transient failures of reads', function (): void {
    Http::fake(authFakes() + [API . '/invoices/ksef/*' => Http::sequence()->push(['title' => 'Service Unavailable'], 503)->push('<Faktura/>', 200)]);

    expect(Ksef::invoice(KSEF_NUMBER))->toBe('<Faktura/>');

    expect(Http::recorded(fn(Request $request): bool => str_contains($request->url(), '/invoices/ksef/')))->toHaveCount(2);
});

it('does not retry client errors, rate limits or invoice submissions', function (): void {
    config()->set('ksef.retry.attempts', 5);
    Http::fake(authFakes() + [
        API . '/invoices/ksef/missing' => Http::response(['status' => 404, 'detail' => 'Faktura nie istnieje'], 404),
        API . '/invoices/ksef/limited' => Http::response(['status' => 429, 'detail' => 'Przekroczono limit'], 429, ['Retry-After' => '30']),
        API . '/sessions/online' => Http::response(['referenceNumber' => '20261104-SO-1'], 201),
        API . '/sessions/online/20261104-SO-1/invoices' => Http::response(['title' => 'Bad Gateway'], 502),
        API . '/sessions/online/20261104-SO-1/close' => Http::response(null, 204),
    ]);

    expect(fn() => Ksef::invoice('missing'))->toThrow(ApiException::class)
        ->and(fn() => Ksef::invoice('limited'))->toThrow(fn(ApiException $exception) => expect($exception->isRateLimited())->toBeTrue()
            ->and($exception->retryAfter())->toBe(30))
        ->and(fn() => Ksef::send(sampleInvoice()))->toThrow(ApiException::class);

    foreach (['/invoices/ksef/missing', '/invoices/ksef/limited', '/sessions/online/20261104-SO-1/invoices', '/sessions/online'] as $path) {
        expect(Http::recorded(fn(Request $request): bool => $request->url() === API . $path))->toHaveCount(1);
    }
});

it('gives up after the configured attempts and can disable retrying', function (): void {
    config()->set('ksef.retry.attempts', 2);
    refreshKsef();
    Http::fake(authFakes() + [API . '/sessions/*' => Http::response([], 500)]);

    expect(fn() => Ksef::sessionStatus('20261104-SO-1'))->toThrow(ApiException::class);
    expect(Http::recorded(fn(Request $request): bool => str_contains($request->url(), '/sessions/')))->toHaveCount(2);

    config()->set('ksef.retry.attempts', 1);
    refreshKsef();

    expect(fn() => Ksef::sessionStatus('20261104-SO-1'))->toThrow(ApiException::class);
    expect(Http::recorded(fn(Request $request): bool => str_contains($request->url(), '/sessions/')))->toHaveCount(3);
});

it('retries connection errors and wraps the last one', function (): void {
    $attempts = 0;
    Http::fake(authFakes() + [API . '/limits/context' => function () use (&$attempts) {
        $attempts++;

        throw new ConnectionException('timed out');
    }]);

    expect(fn() => Ksef::limits())->toThrow(ApiException::class)
        ->and($attempts)->toBe(3);
});

it('classifies transient failures', function (): void {
    expect(RetryPolicy::isTransient(new ConnectionException('x')))->toBeTrue()
        ->and(RetryPolicy::isTransient(new RuntimeException('x')))->toBeFalse()
        ->and((new RetryPolicy(1, 1))->attempts)->toBe(1);
});

it('logs requests to the configured channel without tokens or invoices', function (): void {
    config()->set('ksef.log.channel', 'ksef-test');
    $entries = [];
    $logger = Mockery::mock(Psr\Log\LoggerInterface::class);
    $logger->shouldReceive('log')->andReturnUsing(function (string $level, string $message, array $context) use (&$entries): void {
        $entries[] = [$level, $message, $context];
    });
    Log::shouldReceive('channel')->with('ksef-test')->andReturn($logger);
    Http::fake(authFakes() + [API . '/invoices/ksef/*' => Http::response('<Faktura>secret</Faktura>')]);
    refreshKsef();

    Ksef::invoice(KSEF_NUMBER);

    $download = collect($entries)->first(fn(array $entry): bool => str_contains($entry[2]['url'], '/invoices/ksef/'));
    $json = json_encode($entries, JSON_THROW_ON_ERROR);

    expect($download[0])->toBe('info')
        ->and($download[1])->toBe('KSeF API request')
        ->and($download[2]['method'])->toBe('GET')
        ->and($download[2]['url'])->toBe(API . '/invoices/ksef/' . KSEF_NUMBER)
        ->and($download[2]['status'])->toBe(200)
        ->and($download[2]['duration_ms'])->toBeInt()
        ->and($json)->not->toContain('access-jwt')
        ->and($json)->not->toContain('secret')
        ->and($json)->not->toContain(explode('|', TestCase::TOKEN)[2]);
});

it('masks credential-like query parameters such as upload signatures', function (): void {
    expect(HttpLogger::maskedUrl('https://ksef-upload.blob.core.windows.net/batch/part-1?sv=2024-01-01&sig=abc&se=2026'))
        ->toBe('https://ksef-upload.blob.core.windows.net/batch/part-1?sv=2024-01-01&sig=***&se=2026')
        ->and(HttpLogger::maskedUrl('https://user:pw@api.test/v2/x?access_token=t&page=2'))->toBe('https://api.test/v2/x?access_token=***&page=2');
});

it('adds a section to the about command', function (): void {
    Artisan::call('about', ['--only' => 'ksef', '--json' => true]);

    $about = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($about['ksef'])->toMatchArray(['environment' => 'test', 'authentication' => 'KSeF token', 'offline_certificate' => 'none', 'log_channel' => 'none'])
        ->and($about['ksef']['credentials'])->toContain('CONFIGURED')
        ->and(json_encode($about, JSON_THROW_ON_ERROR))->not->toContain(explode('|', TestCase::TOKEN)[2]);

    config()->set('ksef.token', null);
    config()->set('ksef.certificate.path', '/secure/seal.p12');
    Artisan::call('about', ['--only' => 'ksef', '--json' => true]);

    expect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['ksef']['authentication'])->toBe('certificate (XAdES)');
});

it('pings the API', function (): void {
    Ksef::fake();

    $this->artisan('ksef:ping')->expectsOutputToContain('up to 10000 invoices')->assertSuccessful();

    Ksef::assertSent(fn(Request $request): bool => str_ends_with($request->url(), '/limits/context') && $request->hasHeader('Authorization', 'Bearer fake-access-token'));
});

it('reports a failed ping', function (): void {
    Http::fake(authFakes(450));

    $this->artisan('ksef:ping')->expectsOutputToContain('Nieprawidłowy token')->assertFailed();
});

it('fakes the whole invoicing flow', function (): void {
    Ksef::fake();

    $status = Ksef::send(sampleInvoice());
    $document = Ksef::invoiceDocument(KsefFake::KSEF_NUMBER);
    $batch = Ksef::sendBatch([sampleInvoice()]);
    $session = Ksef::waitForSession($batch);
    $page = Ksef::queryInvoices('Subject2', '2025-08-01', '2025-08-31');

    expect($status->isAccepted())->toBeTrue()
        ->and($status->ksefNumber)->toBe(KsefFake::KSEF_NUMBER)
        ->and($document->grossTotal)->toBe(123.0)
        ->and($session->isSuccessful())->toBeTrue()
        ->and(Ksef::sessionInvoices($batch)[0]->ksefNumber)->toBe(KsefFake::KSEF_NUMBER)
        ->and(Ksef::sessionUpo($batch, $session->upoReferences[0]))->toContain('<Potwierdzenie')
        ->and($page->invoices[0]->ksefNumber)->toBe(KsefFake::KSEF_NUMBER)
        ->and(Ksef::grantPersonPermissions('Pesel', '15062788702', ['InvoiceRead'], 'Księgowość', 'Adam', 'Abacki'))->toBe('20250626-EG-333C814000-C529F710D8-D2');

    Ksef::assertInvoiceSent(fn(string $xml): bool => str_contains($xml, '<P_2>FV/1/11/2026</P_2>'));
    Ksef::assertInvoiceDownloaded(KsefFake::KSEF_NUMBER);
    Ksef::assertSent(fn(Request $request): bool => str_ends_with($request->url(), '/auth/ksef-token'));
    Ksef::assertNotSent(fn(Request $request): bool => str_contains($request->url(), '/permissions/common/grants'));

    expect(Ksef::recorded()->count())->toBeGreaterThan(10);
});

it('accepts response overrides', function (): void {
    Ksef::fake([
        '/invoices/ksef/*' => '<Faktura>override</Faktura>',
        '/sessions/*' => ['status' => ['code' => 445, 'description' => 'Błąd weryfikacji, brak poprawnych faktur']],
    ]);

    expect(Ksef::invoice('X'))->toBe('<Faktura>override</Faktura>')
        ->and(Ksef::session('20250625-SO-1')->isFailed())->toBeTrue();
});

it('fails assertions when nothing matches', function (): void {
    Ksef::fake();
    Ksef::assertNothingSent();
    Ksef::assertNotSent();

    expect(fn() => Ksef::assertInvoiceSent())->toThrow(AssertionFailedError::class)
        ->and(fn() => Ksef::assertInvoiceDownloaded())->toThrow(AssertionFailedError::class)
        ->and(fn() => Ksef::assertSent())->toThrow(AssertionFailedError::class)
        ->and(fn() => Ksef::assertSentCount(1))->toThrow(AssertionFailedError::class);

    Ksef::send(sampleInvoice());

    expect(fn() => Ksef::assertInvoiceSent(fn(string $xml): bool => str_contains($xml, 'FV/2/11/2026')))->toThrow(AssertionFailedError::class);
});

it('ignores requests to other services in assertions', function (): void {
    Ksef::fake();
    Http::fake(['https://other.test/*' => Http::response([])]);
    Http::get('https://other.test/ping');

    Ksef::assertNothingSent();
});
