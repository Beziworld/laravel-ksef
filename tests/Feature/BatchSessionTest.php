<?php

declare(strict_types=1);

use Beziworld\Ksef\Data\BatchSession;
use Beziworld\Ksef\Exceptions\ApiException;
use Beziworld\Ksef\Exceptions\KsefException;
use Beziworld\Ksef\Facades\Ksef;
use Beziworld\Ksef\Support\BatchPackage;
use Beziworld\Ksef\Support\Crypto;
use Beziworld\Ksef\Support\Zip;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const UPLOAD = 'https://ksef-upload.blob.core.windows.net/batch';

/**
 * Reads every file of a ZIP archive with the zip extension.
 *
 * @return array<string, string>
 */
function unzip(string $zip): array
{
    $path = (string) tempnam(sys_get_temp_dir(), 'ksef');
    file_put_contents($path, $zip);
    $archive = new ZipArchive();
    $files = [];

    try {
        expect($archive->open($path))->toBeTrue();

        for ($index = 0; $index < $archive->numFiles; $index++) {
            $name = (string) $archive->getNameIndex($index);
            $files[$name] = (string) $archive->getFromIndex($index);
        }

        $archive->close();
    } finally {
        unlink($path);
    }

    return $files;
}

it('writes ZIP archives that standard tools can read', function (): void {
    $files = ['faktura-1.xml' => str_repeat('<a>zażółć</a>', 200), 'faktura-ł.xml' => '', 'b.xml' => random_bytes(300)];

    expect(unzip(Zip::create($files)))->toBe($files);
})->skip(! class_exists(ZipArchive::class), 'The zip extension is not installed.');

it('splits the package into equal encrypted parts and describes them for KSeF', function (): void {
    $invoices = ['FV-1' => sampleInvoice()->toXml(), 'FV-2' => str_replace('FV/1/11/2026', 'FV/2/11/2026', sampleInvoice()->toXml())];
    $package = BatchPackage::create($invoices, 1000);

    $zip = implode('', array_map(static fn(array $part): string => Crypto::aesDecrypt($part['content'], $package->symmetricKey, $package->initializationVector), $package->parts));
    $file = $package->batchFile();

    expect(count($package->parts))->toBe((int) ceil(strlen($zip) / 1000))
        ->and(count($package->parts))->toBeGreaterThan(1)
        ->and($package->size)->toBe(strlen($zip))
        ->and($package->hash)->toBe(Crypto::sha256($zip))
        ->and($package->invoiceHashes)->toBe(['FV-1.xml' => Crypto::sha256($invoices['FV-1']), 'FV-2.xml' => Crypto::sha256($invoices['FV-2'])])
        ->and($file['fileSize'])->toBe(strlen($zip))
        ->and($file['fileParts'][0])->toBe([
            'ordinalNumber' => 1,
            'fileSize' => strlen($package->parts[0]['content']),
            'fileHash' => Crypto::sha256($package->parts[0]['content']),
        ]);

    if (class_exists(ZipArchive::class)) {
        expect(unzip($zip))->toBe(['FV-1.xml' => $invoices['FV-1'], 'FV-2.xml' => $invoices['FV-2']]);
    }
});

it('enforces the package rules', function (): void {
    expect(fn() => BatchPackage::create([]))->toThrow(KsefException::class, 'at least one invoice')
        ->and(fn() => BatchPackage::create(['a' => '<a/>', 'a.xml' => '<b/>']))->toThrow(KsefException::class, 'already contains')
        ->and(fn() => BatchPackage::create([random_bytes(2000)], 10))->toThrow(KsefException::class, '50 parts')
        ->and(array_keys(BatchPackage::create(['<a/>', '<b/>'])->invoiceHashes))->toBe(['invoice-00001.xml', 'invoice-00002.xml']);
});

it('sends a batch, uploads the parts without the access token and reads the results', function (): void {
    $captured = ['uploads' => []];

    Http::fake(authFakes() + [
        API . '/sessions/batch' => function (Request $request) use (&$captured) {
            $captured['open'] = $request->data();
            $parts = $request->data()['batchFile']['fileParts'];

            return Http::response([
                'referenceNumber' => '20261104-SB-1',
                'partUploadRequests' => array_map(static fn(array $part): array => [
                    'ordinalNumber' => $part['ordinalNumber'],
                    'method' => 'PUT',
                    'url' => UPLOAD . '/part-' . $part['ordinalNumber'] . '?sig=abc',
                    'headers' => ['x-ms-blob-type' => 'BlockBlob', 'Content-Type' => 'application/octet-stream'],
                ], array_reverse($parts)),
            ], 201);
        },
        UPLOAD . '/*' => function (Request $request) use (&$captured) {
            $captured['uploads'][] = $request;

            return Http::response(null, 201);
        },
        API . '/sessions/batch/20261104-SB-1/close' => Http::response(null, 204),
        API . '/sessions/20261104-SB-1' => Http::sequence()
            ->push(['status' => ['code' => 150, 'description' => 'Trwa przetwarzanie']])
            ->push([
                'status' => ['code' => 200, 'description' => 'Sesja przetworzona pomyślnie'],
                'dateCreated' => '2026-11-04T10:00:00+01:00',
                'invoiceCount' => 2,
                'successfulInvoiceCount' => 1,
                'failedInvoiceCount' => 1,
                'upo' => ['pages' => [['referenceNumber' => '20261104-EU-1', 'downloadUrl' => 'https://example.test/upo']]],
            ]),
        API . '/sessions/20261104-SB-1/invoices*' => function (Request $request) {
            if (! $request->hasHeader('x-continuation-token')) {
                return Http::response(['continuationToken' => 'next', 'invoices' => [[
                    'ordinalNumber' => 1,
                    'referenceNumber' => '20261104-EE-1',
                    'invoiceNumber' => 'FV/1/11/2026',
                    'ksefNumber' => '5261040828-20261104-0100A0B0C0D0-AB',
                    'invoiceHash' => 'aGFzaA==',
                    'invoiceFileName' => 'invoice-00001.xml',
                    'acquisitionDate' => '2026-11-04T10:00:05+01:00',
                    'invoicingMode' => 'Batch',
                    'status' => ['code' => 200, 'description' => 'Sukces'],
                ]]]);
            }

            return Http::response(['invoices' => [[
                'ordinalNumber' => 2,
                'referenceNumber' => '20261104-EE-2',
                'invoiceFileName' => 'invoice-00002.xml',
                'status' => ['code' => 450, 'description' => 'Błąd weryfikacji semantyki dokumentu faktury', 'details' => ['Nieprawidłowy NIP']],
            ]]]);
        },
        API . '/sessions/20261104-SB-1/upo/20261104-EU-1' => Http::response((string) file_get_contents(__DIR__ . '/../Fixtures/upo-faktura-kontekst-id-nip.xml'), 200, ['Content-Type' => 'application/xml']),
    ]);

    $batch = Ksef::sendBatch(BatchPackage::create([sampleInvoice()->toXml(), sampleInvoice()->toXml()], 2000), offline: true);

    expect($batch)->toBeInstanceOf(BatchSession::class)
        ->and($batch->referenceNumber)->toBe('20261104-SB-1')
        ->and($batch->partCount)->toBe(count($captured['open']['batchFile']['fileParts']))
        ->and($captured['open']['formCode'])->toBe(['systemCode' => 'FA (3)', 'schemaVersion' => '1-0E', 'value' => 'FA'])
        ->and($captured['open']['offlineMode'])->toBeTrue()
        ->and($captured['open']['encryption']['publicKeyId'])->toBe('key-1')
        ->and(count($captured['uploads']))->toBe($batch->partCount);

    foreach ($captured['uploads'] as $index => $upload) {
        /** @var Request $upload */
        $part = $captured['open']['batchFile']['fileParts'][$index];

        expect($upload->method())->toBe('PUT')
            ->and($upload->url())->toBe(UPLOAD . '/part-' . ($index + 1) . '?sig=abc')
            ->and($upload->hasHeader('Authorization'))->toBeFalse()
            ->and($upload->header('x-ms-blob-type'))->toBe(['BlockBlob'])
            ->and(strlen($upload->body()))->toBe($part['fileSize'])
            ->and(Crypto::sha256($upload->body()))->toBe($part['fileHash']);
    }

    $status = Ksef::waitForSession($batch);
    $invoices = Ksef::sessionInvoices($batch);

    expect($status->isSuccessful())->toBeTrue()
        ->and($status->successfulInvoiceCount)->toBe(1)
        ->and($status->failedInvoiceCount)->toBe(1)
        ->and($status->upoReferences)->toBe(['20261104-EU-1'])
        ->and($invoices)->toHaveCount(2)
        ->and($invoices[0]->ksefNumber)->toBe('5261040828-20261104-0100A0B0C0D0-AB')
        ->and($invoices[0]->status->isAccepted())->toBeTrue()
        ->and($invoices[1]->invoiceFileName)->toBe('invoice-00002.xml')
        ->and($invoices[1]->status->isRejected())->toBeTrue()
        ->and(Ksef::sessionUpo($batch, $status->upoReferences[0]))->toContain('<NumerReferencyjnySesji>');

    Http::assertSent(static fn(Request $request): bool => str_contains($request->url(), '/sessions/batch/20261104-SB-1/close'));
});

it('reports a rejected part upload and a session that does not finish', function (): void {
    Http::fake(authFakes() + [
        API . '/sessions/batch' => Http::response(['referenceNumber' => '20261104-SB-2', 'partUploadRequests' => [
            ['ordinalNumber' => 1, 'method' => 'PUT', 'url' => UPLOAD . '/part-1', 'headers' => []],
        ]], 201),
        UPLOAD . '/*' => Http::response('<Error><Code>AuthenticationFailed</Code></Error>', 403),
        API . '/sessions/20261104-SB-2' => Http::response(['status' => ['code' => 150, 'description' => 'Trwa przetwarzanie']]),
    ]);

    expect(fn() => Ksef::sendBatch([sampleInvoice()]))->toThrow(ApiException::class)
        ->and(fn() => Ksef::waitForSession('20261104-SB-2', 2))->toThrow(ApiException::class, 'the session 20261104-SB-2');

    Http::assertNotSent(static fn(Request $request): bool => str_contains($request->url(), '/close'));
});
