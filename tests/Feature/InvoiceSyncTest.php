<?php

declare(strict_types=1);

use Beziworld\Ksef\Events\InvoiceReceived;
use Beziworld\Ksef\InvoiceSync;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/**
 * Metadata of a received invoice as returned by the metadata query.
 *
 * @return array<string, mixed>
 */
function receivedMetadata(string $ksefNumber, string $storedAt): array
{
    return [
        'ksefNumber' => $ksefNumber,
        'invoiceNumber' => 'FV/' . substr($ksefNumber, -2),
        'issueDate' => '2026-11-02',
        'acquisitionDate' => $storedAt,
        'permanentStorageDate' => $storedAt,
        'seller' => ['nip' => '1111111111', 'name' => 'Dostawca'],
        'buyer' => ['identifier' => ['type' => 'Nip', 'value' => '5261040828'], 'name' => 'Seller sp. z o.o.'],
        'grossAmount' => 123.0,
    ];
}

/**
 * Fakes the metadata query with the given pages and the invoice download.
 *
 * @param list<array<string, mixed>> $pages
 * @param list<array<string, mixed>> $queries Receives the query string and body of every metadata query.
 */
function fakeReceived(array $pages, array &$queries): void
{
    $sequence = Http::sequence();

    foreach ($pages as $page) {
        $sequence->push($page);
    }

    Http::fake(authFakes() + [
        API . '/invoices/query/metadata*' => function (Request $request) use ($sequence, &$queries) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $queries[] = ['query' => $query, 'body' => $request->data()];

            return $sequence($request);
        },
        API . '/invoices/ksef/*' => fn(Request $request) => Http::response('<Faktura>' . basename($request->url()) . '</Faktura>', 200, ['Content-Type' => 'application/xml']),
    ]);
}

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-11-10T12:00:00+00:00');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('downloads received invoices from the high water mark and dispatches events', function (): void {
    Event::fake([InvoiceReceived::class]);
    $queries = [];
    fakeReceived([
        ['hasMore' => true, 'isTruncated' => false, 'invoices' => [receivedMetadata('1111111111-20261102-AAAAAAAAAAAA-01', '2026-11-02T08:00:00.123456+00:00')]],
        ['hasMore' => false, 'isTruncated' => false, 'permanentStorageHwmDate' => '2026-11-10T11:50:00+00:00', 'invoices' => [receivedMetadata('1111111111-20261103-AAAAAAAAAAAA-02', '2026-11-03T09:00:00+00:00')]],
        ['hasMore' => false, 'isTruncated' => false, 'permanentStorageHwmDate' => '2026-11-10T11:55:00+00:00', 'invoices' => []],
    ], $queries);

    $this->artisan('ksef:fetch-invoices')->expectsOutputToContain('Downloaded 2 invoice(s)')->assertSuccessful();

    Event::assertDispatchedTimes(InvoiceReceived::class, 2);
    Event::assertDispatched(InvoiceReceived::class, fn(InvoiceReceived $event): bool => $event->metadata->ksefNumber === '1111111111-20261102-AAAAAAAAAAAA-01'
        && $event->xml === '<Faktura>1111111111-20261102-AAAAAAAAAAAA-01</Faktura>'
        && $event->subjectType === 'Subject2'
        && $event->metadata->permanentStorageDate?->format('u') === '123456');

    expect($queries[0]['query'])->toMatchArray(['sortOrder' => 'Asc', 'pageOffset' => '0', 'pageSize' => '250'])
        ->and($queries[1]['query']['pageOffset'])->toBe('1')
        ->and($queries[0]['body']['subjectType'])->toBe('Subject2')
        ->and($queries[0]['body']['dateRange']['dateType'])->toBe('PermanentStorage')
        ->and($queries[0]['body']['dateRange']['restrictToPermanentStorageHwmDate'])->toBeTrue()
        ->and(CarbonImmutable::parse($queries[0]['body']['dateRange']['from'])->toDateString())->toBe('2026-10-11')
        ->and(app(InvoiceSync::class)->cursor()?->toIso8601String())->toBe('2026-11-10T11:50:00+00:00');

    // The next run starts at the stored high water mark.
    $this->artisan('ksef:fetch-invoices')->expectsOutputToContain('Downloaded 0 invoice(s)')->assertSuccessful();

    expect(CarbonImmutable::parse($queries[2]['body']['dateRange']['from'])->toIso8601String())->toBe('2026-11-10T11:50:00+00:00')
        ->and(app(InvoiceSync::class)->cursor()?->toIso8601String())->toBe('2026-11-10T11:55:00+00:00');
});

it('stops at the limit, continues truncated results and walks windows of at most 100 days', function (): void {
    Event::fake([InvoiceReceived::class]);
    $queries = [];
    fakeReceived([
        // First window (2026-01-01 .. 2026-04-01), truncated by KSeF after one invoice.
        ['hasMore' => true, 'isTruncated' => true, 'invoices' => [receivedMetadata('1111111111-20260105-AAAAAAAAAAAA-01', '2026-01-05T10:00:00+00:00')]],
        ['hasMore' => false, 'isTruncated' => false, 'permanentStorageHwmDate' => '2026-11-10T11:00:00+00:00', 'invoices' => [receivedMetadata('1111111111-20260106-AAAAAAAAAAAA-02', '2026-01-06T10:00:00+00:00')]],
        // Second window, the limit stops the run after its first invoice.
        ['hasMore' => false, 'isTruncated' => false, 'invoices' => [
            receivedMetadata('1111111111-20260501-AAAAAAAAAAAA-03', '2026-05-01T10:00:00+00:00'),
            receivedMetadata('1111111111-20260502-AAAAAAAAAAAA-04', '2026-05-02T10:00:00+00:00'),
        ]],
    ], $queries);

    $count = app(InvoiceSync::class)->fetch('Subject2', 3, '2026-01-01T00:00:00+00:00');

    expect($count)->toBe(3)
        ->and(CarbonImmutable::parse($queries[0]['body']['dateRange']['to'])->toDateString())->toBe('2026-04-01')
        ->and(CarbonImmutable::parse($queries[1]['body']['dateRange']['from'])->toIso8601String())->toBe('2026-01-05T10:00:00+00:00')
        ->and($queries[1]['query']['pageOffset'])->toBe('0')
        ->and(CarbonImmutable::parse($queries[2]['body']['dateRange']['from'])->toDateString())->toBe('2026-04-01')
        ->and(app(InvoiceSync::class)->cursor()?->toIso8601String())->toBe('2026-05-01T10:00:00+00:00');

    Event::assertDispatchedTimes(InvoiceReceived::class, 3);
});

it('keeps the position when KSeF rate limits the download and validates the options', function (): void {
    Event::fake([InvoiceReceived::class]);
    Http::fake(authFakes() + [
        API . '/invoices/query/metadata*' => Http::response(['hasMore' => false, 'isTruncated' => false, 'invoices' => [
            receivedMetadata('1111111111-20261102-AAAAAAAAAAAA-01', '2026-11-02T08:00:00+00:00'),
            receivedMetadata('1111111111-20261103-AAAAAAAAAAAA-02', '2026-11-03T08:00:00+00:00'),
        ]]),
        API . '/invoices/ksef/1111111111-20261102-AAAAAAAAAAAA-01' => Http::response('<Faktura/>'),
        API . '/invoices/ksef/*' => Http::response(['status' => 429, 'title' => 'Too Many Requests', 'detail' => 'Przekroczono limit'], 429, ['Retry-After' => '120']),
    ]);

    $this->artisan('ksef:fetch-invoices', ['--subject' => 'Subject1'])
        ->expectsOutputToContain('run again in 120 seconds')
        ->assertFailed();

    expect(app(InvoiceSync::class)->cursor('Subject1')?->toIso8601String())->toBe('2026-11-02T08:00:00+00:00')
        ->and(app(InvoiceSync::class)->cursor('Subject2'))->toBeNull();

    $this->artisan('ksef:fetch-invoices', ['--subject' => 'Buyer'])->assertExitCode(2);
    $this->artisan('ksef:fetch-invoices', ['--limit' => '0'])->assertExitCode(2);
    $this->artisan('ksef:fetch-invoices', ['--since' => 'not a date'])->assertExitCode(2);

    app(InvoiceSync::class)->reset('Subject1');
    expect(app(InvoiceSync::class)->cursor('Subject1'))->toBeNull();
});

it('parses the received invoice on demand', function (): void {
    $event = new InvoiceReceived(Beziworld\Ksef\Data\InvoiceMetadata::fromArray(receivedMetadata('5261040828-20261104-0100A0B0C0D0-AB', '2026-11-04T10:00:00+00:00')), sampleInvoice()->toXml());

    expect($event->document()->number)->toBe('FV/1/11/2026')
        ->and($event->document()->ksefNumber)->toBe('5261040828-20261104-0100A0B0C0D0-AB');
});
