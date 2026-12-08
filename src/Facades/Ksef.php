<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Facades;

use Beziworld\Ksef\KsefClient;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \Beziworld\Ksef\Data\InvoiceStatus send(\Beziworld\Ksef\Fa3\Invoice|string $invoice)
 * @method static \Beziworld\Ksef\Data\OnlineSession openSession()
 * @method static \Beziworld\Ksef\Data\SubmittedInvoice sendInvoice(\Beziworld\Ksef\Data\OnlineSession $session, \Beziworld\Ksef\Fa3\Invoice|string $invoice)
 * @method static void closeSession(\Beziworld\Ksef\Data\OnlineSession|string $session)
 * @method static array<array-key, mixed> sessionStatus(string $sessionReference)
 * @method static \Beziworld\Ksef\Data\InvoiceStatus invoiceStatus(\Beziworld\Ksef\Data\SubmittedInvoice $invoice)
 * @method static \Beziworld\Ksef\Data\InvoiceStatus waitForInvoice(\Beziworld\Ksef\Data\SubmittedInvoice $invoice)
 * @method static string upo(\Beziworld\Ksef\Data\SubmittedInvoice $invoice)
 * @method static string invoice(string $ksefNumber)
 * @method static \Beziworld\Ksef\Data\InvoicePage queryInvoices(string $subjectType, \DateTimeInterface|string $from, \DateTimeInterface|string $to, string $dateType = 'Invoicing', int $pageOffset = 0, int $pageSize = 100, array<string, mixed> $filters = [])
 * @method static string verificationUrl(\Beziworld\Ksef\Fa3\Invoice|string $invoice)
 * @method static string accessToken()
 * @method static \Beziworld\Ksef\Data\AccessTokens authenticate()
 * @method static array{challenge: string, timestampMs: string} challenge()
 * @method static string authTokenRequest(string $challenge)
 * @method static \Beziworld\Ksef\Data\AccessTokens authenticateWithSignedRequest(string $signedXml)
 * @method static void forgetTokens()
 * @method static array{certificate: string, publicKeyId: ?string} certificate(string $usage)
 * @method static \Beziworld\Ksef\KsefConfig config()
 *
 * @see KsefClient
 */
final class Ksef extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return KsefClient::class;
    }
}
