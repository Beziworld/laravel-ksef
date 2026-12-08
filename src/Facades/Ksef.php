<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Facades;

use Beziworld\Ksef\KsefClient;
use Beziworld\Ksef\Testing\KsefFake;
use Closure;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \Beziworld\Ksef\Data\InvoiceStatus send(\Beziworld\Ksef\Fa3\Invoice|string $invoice, bool $offline = false)
 * @method static \Beziworld\Ksef\Data\OnlineSession openSession()
 * @method static \Beziworld\Ksef\Data\SubmittedInvoice sendInvoice(\Beziworld\Ksef\Data\OnlineSession $session, \Beziworld\Ksef\Fa3\Invoice|string $invoice, bool $offline = false, ?string $hashOfCorrectedInvoice = null)
 * @method static void closeSession(\Beziworld\Ksef\Data\OnlineSession|string $session)
 * @method static \Beziworld\Ksef\Data\BatchSession sendBatch(\Beziworld\Ksef\Support\BatchPackage|array<array-key, \Beziworld\Ksef\Fa3\Invoice|string> $invoices, bool $offline = false)
 * @method static \Beziworld\Ksef\Data\SessionStatus session(string $sessionReference)
 * @method static \Beziworld\Ksef\Data\SessionStatus waitForSession(\Beziworld\Ksef\Data\BatchSession|string $session, ?int $attempts = null)
 * @method static list<\Beziworld\Ksef\Data\SessionInvoice> sessionInvoices(\Beziworld\Ksef\Data\BatchSession|string $session, int $pageSize = 100)
 * @method static string sessionUpo(\Beziworld\Ksef\Data\BatchSession|string $session, string $upoReference)
 * @method static array<array-key, mixed> sessionStatus(string $sessionReference)
 * @method static \Beziworld\Ksef\Data\InvoiceStatus invoiceStatus(\Beziworld\Ksef\Data\SubmittedInvoice $invoice)
 * @method static \Beziworld\Ksef\Data\InvoiceStatus waitForInvoice(\Beziworld\Ksef\Data\SubmittedInvoice $invoice)
 * @method static string upo(\Beziworld\Ksef\Data\SubmittedInvoice $invoice)
 * @method static string invoice(string $ksefNumber)
 * @method static \Beziworld\Ksef\Fa3\InvoiceDocument invoiceDocument(string $ksefNumber)
 * @method static \Beziworld\Ksef\Data\InvoicePage queryInvoices(string $subjectType, \DateTimeInterface|string $from, \DateTimeInterface|string $to, string $dateType = 'Invoicing', int $pageOffset = 0, int $pageSize = 100, array<string, mixed> $filters = [], bool $restrictToPermanentStorageHwmDate = false)
 * @method static string verificationUrl(\Beziworld\Ksef\Fa3\Invoice|string $invoice)
 * @method static string certificateVerificationUrl(\Beziworld\Ksef\Fa3\Invoice|string $invoice, ?\Beziworld\Ksef\Support\OfflineCertificate $certificate = null)
 * @method static \Beziworld\Ksef\Data\OfflineInvoice issueOffline(\Beziworld\Ksef\Fa3\Invoice|string $invoice, \Beziworld\Ksef\Enums\OfflineMode $mode = \Beziworld\Ksef\Enums\OfflineMode::Offline24, ?\Beziworld\Ksef\Support\OfflineCertificate $certificate = null)
 * @method static \Beziworld\Ksef\Data\InvoiceStatus sendOffline(\Beziworld\Ksef\Data\OfflineInvoice|string $invoice)
 * @method static string grantPersonPermissions(string $identifierType, string $identifier, list<string> $permissions, string $description, ?string $firstName = null, ?string $lastName = null, array<string, mixed>|null $subjectDetails = null)
 * @method static string revokePermission(string $permissionId)
 * @method static \Beziworld\Ksef\Data\PermissionPage queryPersonPermissions(string $queryType = 'PermissionsGrantedInCurrentContext', array<string, mixed> $filters = [], int $pageOffset = 0, int $pageSize = 100)
 * @method static \Beziworld\Ksef\Data\PermissionOperationStatus permissionOperation(string $referenceNumber)
 * @method static string accessToken()
 * @method static \Beziworld\Ksef\Data\AccessTokens authenticate()
 * @method static array{challenge: string, timestampMs: string} challenge()
 * @method static string authTokenRequest(string $challenge)
 * @method static \Beziworld\Ksef\Data\AccessTokens authenticateWithSignedRequest(string $signedXml)
 * @method static void forgetTokens()
 * @method static array{certificate: string, publicKeyId: ?string} certificate(string $usage)
 * @method static \Beziworld\Ksef\KsefConfig config()
 * @method static array<array-key, mixed> limits()
 *
 * @see KsefClient
 */
final class Ksef extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return KsefClient::class;
    }

    /**
     * Replaces KSeF HTTP responses with canned ones for the current test.
     *
     * @param array<string, mixed> $responses Overrides keyed by an API path pattern, see KsefFake::fake().
     */
    public static function fake(array $responses = []): KsefFake
    {
        /** @var array<string, array<array-key, mixed>|string|\GuzzleHttp\Promise\PromiseInterface|\Illuminate\Http\Client\Response|(Closure(\Illuminate\Http\Client\Request): mixed)> $responses */
        return self::testDouble()->fake($responses);
    }

    /**
     * @param (Closure(\Illuminate\Http\Client\Request): bool)|null $callback
     */
    public static function assertSent(?Closure $callback = null): void
    {
        self::testDouble()->assertSent($callback);
    }

    /**
     * @param (Closure(\Illuminate\Http\Client\Request): bool)|null $callback
     */
    public static function assertNotSent(?Closure $callback = null): void
    {
        self::testDouble()->assertNotSent($callback);
    }

    public static function assertSentCount(int $count): void
    {
        self::testDouble()->assertSentCount($count);
    }

    public static function assertNothingSent(): void
    {
        self::testDouble()->assertNothingSent();
    }

    /**
     * @param (Closure(string): bool)|null $callback Receives the decrypted invoice XML.
     */
    public static function assertInvoiceSent(?Closure $callback = null): void
    {
        self::testDouble()->assertInvoiceSent($callback);
    }

    public static function assertInvoiceDownloaded(?string $ksefNumber = null): void
    {
        self::testDouble()->assertInvoiceDownloaded($ksefNumber);
    }

    /**
     * @param (Closure(\Illuminate\Http\Client\Request): bool)|null $callback
     * @return Collection<int, \Illuminate\Http\Client\Request>
     */
    public static function recorded(?Closure $callback = null): Collection
    {
        return self::testDouble()->recorded($callback);
    }

    private static function testDouble(): KsefFake
    {
        return new KsefFake(static::getFacadeApplication()?->make(HttpFactory::class) ?? new HttpFactory());
    }
}
