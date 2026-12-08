<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Testing;

use Beziworld\Ksef\Enums\Environment;
use Beziworld\Ksef\Fa3\Address;
use Beziworld\Ksef\Fa3\Invoice;
use Beziworld\Ksef\Fa3\Line;
use Beziworld\Ksef\Fa3\Party;
use Beziworld\Ksef\Fa3\VatRate;
use Beziworld\Ksef\Support\Crypto;
use Carbon\CarbonImmutable;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use phpseclib3\Crypt\RSA;
use phpseclib3\File\X509;
use PHPUnit\Framework\Assert as PHPUnit;
use Throwable;

/**
 * Test double for applications that use the KSeF client.
 *
 * It works at the HTTP layer: it registers canned KSeF responses on the
 * application's HTTP client factory, so the real client, its encryption and
 * its data objects run unchanged while no request leaves the test. The fake
 * publishes its own public key certificate and keeps the private key, so the
 * invoices sent in interactive sessions can be decrypted and inspected.
 * Assertions inspect only the requests sent to the KSeF API hosts.
 */
final class KsefFake
{
    public const string KSEF_NUMBER = '5265877635-20250826-0100001AF629-AF';

    public const string SESSION_REFERENCE = '20250625-SO-2C3E6C8000-B675CF5D68-07';

    public const string UPLOAD_URL = 'https://ksef-fake-upload.test/batch';

    private static ?RSA\PrivateKey $key = null;

    private static ?string $certificate = null;

    public function __construct(private readonly HttpFactory $http) {}

    /**
     * Registers the canned responses.
     *
     * @param array<string, array<array-key, mixed>|string|PromiseInterface|Response|(Closure(Request): mixed)> $responses
     *        Overrides keyed by an API path pattern such as "/invoices/ksef/*" or "/sessions/*". An array
     *        becomes a JSON response with HTTP 200, a string an XML response with HTTP 200.
     */
    public function fake(array $responses = []): self
    {
        $stubs = [];

        foreach ($responses + $this->defaults() as $path => $response) {
            $stub = match (true) {
                is_array($response) => HttpFactory::response($response),
                is_string($response) => HttpFactory::response($response, 200, ['Content-Type' => 'application/xml']),
                default => $response,
            };

            foreach (self::hosts() as $host) {
                $stubs[$host . '/' . ltrim($path, '/')] = $stub;
            }
        }

        $stubs[self::UPLOAD_URL . '/*'] = HttpFactory::response(null, 201);

        $this->http->fake($stubs);

        return $this;
    }

    /**
     * Asserts that at least one KSeF request matched the callback.
     *
     * @param (Closure(Request): bool)|null $callback
     */
    public function assertSent(?Closure $callback = null): void
    {
        PHPUnit::assertTrue($this->recorded($callback)->isNotEmpty(), 'No matching KSeF request was sent.');
    }

    /**
     * @param (Closure(Request): bool)|null $callback
     */
    public function assertNotSent(?Closure $callback = null): void
    {
        PHPUnit::assertTrue($this->recorded($callback)->isEmpty(), 'An unexpected KSeF request was sent.');
    }

    public function assertSentCount(int $count): void
    {
        PHPUnit::assertCount($count, $this->recorded(), sprintf('Expected %d KSeF requests, %d were sent.', $count, $this->recorded()->count()));
    }

    public function assertNothingSent(): void
    {
        $this->assertSentCount(0);
    }

    /**
     * Asserts that an invoice was sent in an interactive session, optionally matching its decrypted XML.
     *
     * @param (Closure(string): bool)|null $callback Receives the invoice XML.
     */
    public function assertInvoiceSent(?Closure $callback = null): void
    {
        $matching = array_filter($this->sentInvoices(), static fn(string $xml): bool => $callback === null || $callback($xml));

        PHPUnit::assertNotEmpty($matching, 'No matching invoice was sent to KSeF.');
    }

    /**
     * Asserts that an invoice was downloaded, optionally the one with the given KSeF number.
     */
    public function assertInvoiceDownloaded(?string $ksefNumber = null): void
    {
        $this->assertSent(static fn(Request $request): bool => $request->method() === 'GET'
            && preg_match('#/invoices/ksef/([^/?]+)$#', self::path($request), $match) === 1
            && ($ksefNumber === null || rawurldecode($match[1]) === $ksefNumber));
    }

    /**
     * Requests sent to the KSeF API, optionally filtered by the callback.
     *
     * @param (Closure(Request): bool)|null $callback
     * @return Collection<int, Request>
     */
    public function recorded(?Closure $callback = null): Collection
    {
        $hosts = array_map(static fn(string $url): mixed => parse_url($url, PHP_URL_HOST), self::hosts());

        return $this->http->recorded()
            ->map(static fn(array $pair): Request => $pair[0])
            ->filter(static fn(Request $request): bool => in_array(parse_url($request->url(), PHP_URL_HOST), $hosts, true)
                && ($callback === null || $callback($request)))
            ->values();
    }

    /**
     * Decrypted XML of every invoice sent in an interactive session, in the order of sending.
     *
     * @return list<string>
     */
    public function sentInvoices(): array
    {
        $invoices = [];
        $key = null;
        $iv = null;

        foreach ($this->recorded(static fn(Request $request): bool => $request->method() === 'POST') as $request) {
            $path = self::path($request);
            $data = $request->data();

            if (str_ends_with($path, '/sessions/online') && is_array($data['encryption'] ?? null)) {
                $key = self::decryptKey((string) ($data['encryption']['encryptedSymmetricKey'] ?? ''));
                $iv = base64_decode((string) ($data['encryption']['initializationVector'] ?? ''), true);
            } elseif (preg_match('#/sessions/online/[^/]+/invoices$#', $path) === 1 && is_string($key) && is_string($iv)) {
                try {
                    $invoices[] = Crypto::aesDecrypt((string) base64_decode((string) ($data['encryptedInvoiceContent'] ?? ''), true), $key, $iv);
                } catch (Throwable) {
                    // A payload that does not decrypt with the session key is not an invoice of this session.
                }
            }
        }

        return $invoices;
    }

    /**
     * Base64 DER certificate published by the fake as the KSeF public key certificate.
     */
    public static function certificate(): string
    {
        if (self::$certificate !== null) {
            return self::$certificate;
        }

        $key = RSA::createKey(2048)->withPadding(RSA::SIGNATURE_PKCS1);

        $subject = new X509();
        $subject->setDNProp('id-at-commonName', 'KSeF fake');
        $subject->setPublicKey($key->getPublicKey());

        $issuer = new X509();
        $issuer->setPrivateKey($key);
        $issuer->setDN($subject->getDN());

        $signer = new X509();
        $signed = $signer->sign($issuer, $subject);
        $pem = $signer->saveX509(is_array($signed) ? $signed : []);

        self::$key = $key;

        return self::$certificate = trim(str_replace(['-----BEGIN CERTIFICATE-----', '-----END CERTIFICATE-----', "\r", "\n"], '', $pem));
    }

    /**
     * A small FA(3) invoice returned by the fake invoice download.
     */
    public static function invoiceXml(string $sellerNip = '5265877635'): string
    {
        return Invoice::make('FV/1/08/2025')
            ->issuedAt('2025-08-26')
            ->seller(Party::company($sellerNip, 'Sprzedawca sp. z o.o.', new Address('ul. Kwiatowa 1', '00-001 Warszawa')))
            ->buyer(Party::company('1111111111', 'Nabywca sp. z o.o.', new Address('ul. Polna 1', '00-001 Warszawa')))
            ->addLine(new Line('Usługa', 1, 100.0, VatRate::Rate23))
            ->createdAt('2025-08-26T10:00:00Z')
            ->toXml();
    }

    /**
     * @return array<string, array<array-key, mixed>|string|PromiseInterface|(Closure(Request): mixed)>
     */
    private function defaults(): array
    {
        $now = CarbonImmutable::now();
        $authentication = HttpFactory::response([
            'referenceNumber' => '20250514-AU-2DFC46C000-3AC6D5877F-D4',
            'authenticationToken' => ['token' => 'fake-authentication-token', 'validUntil' => $now->addMinutes(15)->toIso8601String()],
        ], 202);
        $operation = HttpFactory::response(['referenceNumber' => '20250626-EG-333C814000-C529F710D8-D2'], 202);
        $upo = (string) file_get_contents(__DIR__ . '/../../resources/fake/upo.xml');
        $metadata = [
            'ksefNumber' => self::KSEF_NUMBER,
            'invoiceNumber' => 'FV/1/08/2025',
            'issueDate' => '2025-08-26',
            'invoicingDate' => '2025-08-26T10:00:00+00:00',
            'acquisitionDate' => '2025-08-26T10:00:05+00:00',
            'permanentStorageDate' => '2025-08-26T10:00:07+00:00',
            'seller' => ['nip' => '5265877635', 'name' => 'Sprzedawca sp. z o.o.'],
            'buyer' => ['identifier' => ['type' => 'Nip', 'value' => '1111111111'], 'name' => 'Nabywca sp. z o.o.'],
            'netAmount' => 100.0,
            'vatAmount' => 23.0,
            'grossAmount' => 123.0,
            'currency' => 'PLN',
            'invoicingMode' => 'Online',
            'invoiceType' => 'Vat',
        ];

        return [
            '/auth/challenge' => ['challenge' => '20250514-CR-226FB7B000-3ACF9BE4C0-10', 'timestamp' => $now->toIso8601String(), 'timestampMs' => $now->getTimestampMs()],
            '/security/public-key-certificates' => [[
                'certificate' => self::certificate(),
                'publicKeyId' => 'fake-key',
                'validFrom' => $now->subYear()->toIso8601String(),
                'validTo' => $now->addYear()->toIso8601String(),
                'usage' => ['KsefTokenEncryption', 'SymmetricKeyEncryption'],
            ]],
            '/auth/ksef-token' => $authentication,
            '/auth/xades-signature*' => $authentication,
            '/auth/token/redeem' => [
                'accessToken' => ['token' => 'fake-access-token', 'validUntil' => $now->addMinutes(15)->toIso8601String()],
                'refreshToken' => ['token' => 'fake-refresh-token', 'validUntil' => $now->addDays(7)->toIso8601String()],
            ],
            '/auth/token/refresh' => ['accessToken' => ['token' => 'fake-access-token', 'validUntil' => $now->addMinutes(15)->toIso8601String()]],
            '/auth/*' => ['status' => ['code' => 200, 'description' => 'Uwierzytelnianie zakończone sukcesem']],
            '/sessions/online' => HttpFactory::response(['referenceNumber' => self::SESSION_REFERENCE, 'validUntil' => $now->addHours(12)->toIso8601String()], 201),
            '/sessions/online/*/invoices' => HttpFactory::response(['referenceNumber' => '20250625-EE-319D7EE000-B67F415CDC-2C'], 202),
            '/sessions/online/*/close' => HttpFactory::response(null, 204),
            '/sessions/batch' => static function (Request $request): PromiseInterface {
                $parts = is_array($request->data()['batchFile']['fileParts'] ?? null) ? $request->data()['batchFile']['fileParts'] : [];

                return HttpFactory::response([
                    'referenceNumber' => self::SESSION_REFERENCE,
                    'partUploadRequests' => array_map(static fn(mixed $part): array => [
                        'ordinalNumber' => is_array($part) ? $part['ordinalNumber'] ?? 1 : 1,
                        'method' => 'PUT',
                        'url' => self::UPLOAD_URL . '/part-' . (is_array($part) ? $part['ordinalNumber'] ?? 1 : 1),
                        'headers' => ['x-ms-blob-type' => 'BlockBlob'],
                    ], $parts),
                ], 201);
            },
            '/sessions/batch/*/close' => HttpFactory::response(null, 204),
            '/sessions/*/invoices/*/upo' => $upo,
            '/sessions/*/upo/*' => $upo,
            '/sessions/*/invoices/*' => [
                'ordinalNumber' => 1,
                'invoiceNumber' => 'FV/1/08/2025',
                'ksefNumber' => self::KSEF_NUMBER,
                'referenceNumber' => '20250625-EE-319D7EE000-B67F415CDC-2C',
                'acquisitionDate' => '2025-08-26T10:00:05+00:00',
                'status' => ['code' => 200, 'description' => 'Sukces'],
            ],
            '/sessions/*/invoices*' => ['invoices' => [[
                'ordinalNumber' => 1,
                'invoiceNumber' => 'FV/1/08/2025',
                'ksefNumber' => self::KSEF_NUMBER,
                'referenceNumber' => '20250625-EE-319D7EE000-B67F415CDC-2C',
                'invoiceFileName' => 'invoice-00001.xml',
                'status' => ['code' => 200, 'description' => 'Sukces'],
            ]]],
            '/sessions/*' => [
                'status' => ['code' => 200, 'description' => 'Sesja przetworzona pomyślnie'],
                'dateCreated' => $now->toIso8601String(),
                'invoiceCount' => 1,
                'successfulInvoiceCount' => 1,
                'failedInvoiceCount' => 0,
                'upo' => ['pages' => [['referenceNumber' => '20250901-EU-2EBD6FA000-242EB9B66D-43']]],
            ],
            '/invoices/ksef/*' => self::invoiceXml(),
            '/invoices/query/metadata*' => ['hasMore' => false, 'isTruncated' => false, 'permanentStorageHwmDate' => '2025-08-26T10:00:07+00:00', 'invoices' => [$metadata]],
            '/limits/context' => [
                'onlineSession' => ['maxInvoiceSizeInMB' => 1, 'maxInvoiceWithAttachmentSizeInMB' => 3, 'maxInvoices' => 10000],
                'batchSession' => ['maxInvoiceSizeInMB' => 1, 'maxInvoiceWithAttachmentSizeInMB' => 3, 'maxInvoices' => 10000],
            ],
            '/permissions/persons/grants' => $operation,
            '/permissions/common/grants/*' => $operation,
            '/permissions/query/persons/grants*' => ['hasMore' => false, 'permissions' => []],
            '/permissions/operations/*' => ['status' => ['code' => 200, 'description' => 'Operacja zakończona sukcesem']],
        ];
    }

    /**
     * @return list<string>
     */
    private static function hosts(): array
    {
        return array_map(static fn(Environment $environment): string => $environment->apiUrl(), Environment::cases());
    }

    private static function decryptKey(string $encrypted): ?string
    {
        self::certificate();
        $plain = self::$key?->withPadding(RSA::ENCRYPTION_OAEP)->withHash('sha256')->withMGFHash('sha256')->decrypt((string) base64_decode($encrypted, true));

        return is_string($plain) ? $plain : null;
    }

    private static function path(Request $request): string
    {
        $path = parse_url($request->url(), PHP_URL_PATH);

        return is_string($path) ? $path : '';
    }
}
