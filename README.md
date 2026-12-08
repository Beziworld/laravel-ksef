# Laravel KSeF

[![tests](https://github.com/beziworld/laravel-ksef/actions/workflows/tests.yml/badge.svg)](https://github.com/beziworld/laravel-ksef/actions/workflows/tests.yml)
[![Latest Version](https://img.shields.io/packagist/v/beziworld/laravel-ksef.svg)](https://packagist.org/packages/beziworld/laravel-ksef)
[![License](https://img.shields.io/packagist/l/beziworld/laravel-ksef.svg)](LICENSE.md)

KSeF 2.0 (Krajowy System e-Faktur, the Polish National e-Invoicing System) client for Laravel:

- authentication with a KSeF token (RSA-OAEP SHA-256) or a XAdES-signed request (qualified or KSeF certificate), with cached and refreshed access tokens
- encrypted interactive and batch sessions (AES-256-CBC), with collective UPO
- a fluent FA(3) invoice builder that validates against the official XSD shipped with the package
- invoice status, KSeF number, UPO, invoice download (raw XML or parsed FA(3) document), metadata queries and incremental download of received invoices with events
- the KOD I verification link for the QR code printed on invoice visualisations, and offline invoicing with the certificate-signed KOD II link

[Polska wersja dokumentacji](README.pl.md)

## Requirements

PHP 8.3+, Laravel 12 or 13, `ext-openssl`, `ext-dom`. RSA-OAEP with SHA-256 is handled by
[phpseclib](https://phpseclib.com), because PHP's `openssl_public_encrypt()` only supports OAEP with SHA-1, which KSeF rejects.

## Installation

```bash
composer require beziworld/laravel-ksef
php artisan vendor:publish --tag=ksef-config   # optional
```

```dotenv
KSEF_ENVIRONMENT=test        # test | demo | production
KSEF_NIP=5261040828          # context: the taxpayer the application acts for
KSEF_TOKEN=20251104-EC-...   # KSeF token with the InvoiceWrite / InvoiceRead permissions
KSEF_SYSTEM_INFO="My ERP"    # stored in the invoice header (SystemInfo)
KSEF_CACHE_STORE=            # cache store for tokens and certificates, default store when empty
```

Generate the token in the KSeF application of the selected environment (Tokens section). The TEST environment accepts
fictitious data, DEMO is the pre-production environment and PRODUCTION issues legally binding invoices.

### Certificate authentication (XAdES)

Instead of a KSeF token, the application can sign the authentication request (`AuthTokenRequest`) with a qualified
certificate (personal certificate or company seal) or with a KSeF certificate of the Authentication type. Signing uses
the optional package [beziworld/laravel-xades](https://github.com/beziworld/laravel-xades):

```bash
composer require beziworld/laravel-xades
```

```dotenv
KSEF_AUTH_METHOD=certificate            # optional: token | certificate (token wins when both are set)
KSEF_CERTIFICATE_PATH=/secure/seal.p12  # PKCS#12 bundle, or a PEM certificate together with KSEF_CERTIFICATE_KEY
KSEF_CERTIFICATE_PASSWORD=secret        # PKCS#12 password or PEM key passphrase
KSEF_CERTIFICATE_SUBJECT=certificateSubject   # or certificateFingerprint
KSEF_VERIFY_CERTIFICATE_CHAIN=false     # TEST only: make KSeF check the chain of a self-signed certificate
```

`Ksef::accessToken()` and every other call then authenticate with an enveloped XAdES-BES signature. On DEMO and
PRODUCTION KSeF checks qualified certificates with OCSP/CRL, so the authentication may stay "in progress" for a while;
raise `KSEF_POLL_ATTEMPTS` if it times out. A KSeF certificate is verified immediately.

When the signature is made elsewhere (hardware token, signing service, Profil Zaufany), build and send the document
yourself:

```php
$challenge = Ksef::challenge()['challenge'];
$xml = Ksef::authTokenRequest($challenge);          // unsigned AuthTokenRequest for KSEF_NIP
$tokens = Ksef::authenticateWithSignedRequest($signedXml);
```

## Build an FA(3) invoice

```php
use Beziworld\Ksef\Fa3\Address;
use Beziworld\Ksef\Fa3\Invoice;
use Beziworld\Ksef\Fa3\Line;
use Beziworld\Ksef\Fa3\Party;
use Beziworld\Ksef\Fa3\PaymentMethod;
use Beziworld\Ksef\Fa3\VatRate;

$invoice = Invoice::make('FV/12/11/2026')
    ->issuedAt('2026-11-04')
    ->soldAt('2026-11-03')
    ->seller(Party::company('5261040828', 'ACME Sp. z o.o.', Address::polish('ul. Prosta 1', '00-001', 'Warszawa'), 'faktury@acme.pl'))
    ->buyer(Party::company('1234563218', 'Klient S.A.', Address::polish('ul. Polna 5', '30-001', 'Kraków')))
    ->addLine(new Line('Website development', quantity: 1, unitNetPrice: 5000.00, vatRate: VatRate::Rate23, unit: 'usł.'))
    ->addLine(new Line('Book', quantity: 2, unitNetPrice: 39.99, vatRate: VatRate::Rate5))
    ->payment(PaymentMethod::Transfer, dueDate: '2026-11-18', bankAccount: 'PL61 1090 1014 0000 0712 1981 2874');

$xml = $invoice->validate();   // FA(3) XML, validated against the bundled XSD
```

The builder calculates the P_13_x / P_14_x totals per VAT rate and the gross total P_15; VAT is rounded once per rate.

| Case | How |
|---|---|
| Consumer (no NIP) | `Party::consumer('Jan Kowalski', $address)` |
| EU company | `Party::euCompany('DE', '123456789', 'Kunde GmbH', $address)` with `VatRate::ZeroIntraCommunity` |
| Non-EU company | `Party::foreignCompany('US', '12-3456789', 'Client Inc.', $address)` with `VatRate::ZeroExport` |
| Foreign currency | `->currency('EUR', 4.2512)` adds the VAT converted to PLN (P_14_xW) |
| Exempt / reverse charge | `VatRate::Exempt` / `VatRate::ReverseCharge` (annotations are set automatically) |
| Already paid | `->paid('2026-11-04')` |
| GTU code, PKWiU, GTIN | `new Line(..., gtu: 'GTU_12', pkwiu: '62.01.11.0', gtin: '5901234123457')` |

Plain "0%" does not exist in FA(3): use `ZeroDomestic` (0 KR), `ZeroIntraCommunity` (0 WDT) or `ZeroExport` (0 EX).

### Correction invoice (KOR)

```php
use Beziworld\Ksef\Fa3\CorrectedInvoice;

$correction = Invoice::make('FK/1/11/2026')
    ->seller($seller)->buyer($buyer)
    ->correcting(new CorrectedInvoice('FV/12/11/2026', '2026-11-04', ksefNumber: '5261040828-20261104-0100A0B0C0D0-AB'), 'Discount')
    ->addLine(new Line('Website development', 1, 5000.00, VatRate::Rate23, before: true))   // state before
    ->addLine(new Line('Website development', 1, 4500.00, VatRate::Rate23));                // state after
```

The totals of a correction are the differences (here -500.00 net, -115.00 VAT).

## Send to KSeF

```php
use Beziworld\Ksef\Facades\Ksef;

$status = Ksef::send($invoice);   // opens a session, sends, closes the session and waits for the result

if ($status->isAccepted()) {
    $invoiceModel->update(['ksef_number' => $status->ksefNumber]);
} else {
    logger()->warning('KSeF rejected the invoice', ['code' => $status->code, 'details' => $status->details]);
}
```

`send()` accepts an `Invoice` or ready FA(3) XML (for example generated by another system).

For many invoices, reuse one session:

```php
$session = Ksef::openSession();

try {
    $submitted = collect($invoices)->map(fn (Invoice $invoice) => Ksef::sendInvoice($session, $invoice));
} finally {
    Ksef::closeSession($session);
}

foreach ($submitted as $item) {
    $status = Ksef::waitForInvoice($item);   // or Ksef::invoiceStatus($item) from a queued job
    $upo = $status->isAccepted() ? Ksef::upo($item) : null;
}
```

Store `SubmittedInvoice::$sessionReferenceNumber` and `$invoiceReferenceNumber` to read the status and UPO later.
Status codes: 100/150 processing, 200 accepted (KSeF number assigned), 440 duplicate, 450 semantic error.

## Batch sessions

Many invoices go faster in one batch session. The package zips them, splits the ZIP into parts of at most 100 MB,
encrypts every part with the session key, uploads the parts (without the access token, as KSeF requires) and closes
the session. KSeF processes it asynchronously:

```php
$batch = Ksef::sendBatch(['FV-1-11-2026' => $xml1, 'FV-2-11-2026' => $invoice2]); // string keys name the files

$status = Ksef::waitForSession($batch, attempts: 120);  // SessionStatus, raise the attempts for large batches
$status->successfulInvoiceCount;
$status->failedInvoiceCount;

foreach (Ksef::sessionInvoices($batch) as $result) {
    $result->invoiceFileName;      // FV-1-11-2026.xml
    $result->ksefNumber;           // null when rejected
    $result->status->description;  // rejection reason
}

$upo = Ksef::sessionUpo($batch, $status->upoReferences[0]);  // collective UPO (XML)
```

`$batch->invoiceHashes` maps file names to the SHA-256 of each invoice. A package holds at most 50 parts and 5 GB;
larger sets must be split into several batches. Pass `offline: true` for invoices issued in offline mode.
`Ksef::session($reference)` reads the status of any interactive or batch session.

## Received invoices and downloads

```php
$page = Ksef::queryInvoices('Subject2', now()->startOfMonth(), now());   // Subject1 = issued, Subject2 = received

foreach ($page->invoices as $meta) {
    $xml = Ksef::invoice($meta->ksefNumber);
}
```

`InvoicePage::$hasMore` tells whether to ask for the next page (`pageOffset`); `isTruncated` means KSeF reached its
result limit, so narrow the date range.

### Reading FA(3) invoices

`Ksef::invoice()` returns the XML exactly as stored in KSeF. `Ksef::invoiceDocument()` downloads and parses it into
a read-only `InvoiceDocument`; `InvoiceDocument::fromXml()` parses XML from any other source:

```php
use Beziworld\Ksef\Fa3\InvoiceDocument;

$document = Ksef::invoiceDocument($meta->ksefNumber);   // or InvoiceDocument::fromXml($xml, $ksefNumber)

$document->number;                     // P_2
$document->issueDate;                  // CarbonImmutable
$document->seller->identifier;         // NIP; seller and buyer are Fa3\Party objects
$document->buyer->name;
$document->grossTotal;                 // P_15
$document->totals;                     // ['P_13_1' => 43.6, 'P_14_1' => 10.03, ...]
$document->lines[0]->vatRate;          // Fa3\VatRate, also name, quantity, unitNetPrice, netValue, ...
$document->paymentMethod;              // Fa3\PaymentMethod, with dueDate and bankAccount
$document->corrected;                  // Fa3\CorrectedInvoice for corrections (isCorrection())
$document->value('fa:Fa/fa:OkresFa/fa:P_6_Od');   // any other element, "fa" is the FA(3) namespace
```

### Incremental download of received invoices

`ksef:fetch-invoices` downloads the invoices stored in KSeF since the previous run and dispatches an
`InvoiceReceived` event for each. It queries by the permanent storage date restricted to the high water mark (HWM),
below which KSeF guarantees the list is complete, and keeps the position in the cache after every invoice:

```php
// routes/console.php
Schedule::command('ksef:fetch-invoices --limit=50')->everyFifteenMinutes()->withoutOverlapping();

// a listener
use Beziworld\Ksef\Events\InvoiceReceived;

Event::listen(function (InvoiceReceived $event): void {
    PurchaseInvoice::firstOrCreate(
        ['ksef_number' => $event->metadata->ksefNumber],   // deduplicate: an invoice can arrive twice
        ['xml' => $event->xml, 'gross' => $event->document()->grossTotal],
    );
});
```

Options: `--subject=Subject1` reads issued invoices (default `Subject2`, received), `--since=2026-11-01` overrides the
stored position, `--reset` forgets it, `--limit` caps the downloads. The first run reads the last 30 days. KSeF allows
20 metadata queries and 64 downloads per hour; after HTTP 429 the command stops, keeps the position and the next run
continues. The same logic is available as `app(Beziworld\Ksef\InvoiceSync::class)->fetch()`. For very large volumes
KSeF recommends invoice exports, which this package does not implement.

## QR code (KOD I)

Every invoice visualisation (PDF, printout) must carry a QR code with the verification link:

```php
$url = Ksef::verificationUrl($xml);
// https://qr.ksef.mf.gov.pl/invoice/5261040828/04-11-2026/<base64url(sha256(xml))>
```

Pass exactly the XML that was sent to KSeF: the link contains its SHA-256 hash. Render the QR code with any library
(for example `simplesoftwareio/simple-qrcode`) and print the KSeF number below it.

## Offline mode (KOD II)

When an invoice is issued outside KSeF (offline24 by choice, during an announced KSeF unavailability or an emergency),
the buyer receives it with two QR codes and the invoice is submitted later. KOD II is a link signed with a KSeF
certificate of the **Offline** type (an Authentication certificate must not be used):

```dotenv
KSEF_OFFLINE_CERTIFICATE_PATH=/secure/ksef-offline.p12   # or a PEM certificate with KSEF_OFFLINE_CERTIFICATE_KEY
KSEF_OFFLINE_CERTIFICATE_PASSWORD=secret
```

```php
use Beziworld\Ksef\Data\OfflineInvoice;
use Beziworld\Ksef\Enums\OfflineMode;

$offline = Ksef::issueOffline($invoice, OfflineMode::Offline24);

$offline->xml;              // store it unchanged: both links contain its hash
$offline->verificationUrl;  // KOD I, print the label OfflineInvoice::LABEL_OFFLINE ("OFFLINE")
$offline->certificateUrl;   // KOD II, print the label OfflineInvoice::LABEL_CERTIFICATE ("CERTYFIKAT")

// Later, within the deadline of the mode:
$status = Ksef::sendOffline($offline);   // or Ksef::sendOffline($storedXml)
$status->ksefNumber;
```

`Ksef::send($xml, offline: true)` and `Ksef::sendInvoice($session, $xml, offline: true)` mark any invoice as issued
offline. A rejected offline invoice is replaced with a technical correction sent with
`Ksef::sendInvoice($session, $fixedXml, hashOfCorrectedInvoice: $rejectedOffline->hash)`.

The package does not compute submission deadlines: offline24 and unavailability invoices are due by the next working
day (after the issue date or after the unavailability ends), emergency invoices within 7 working days after the
emergency ends. A total failure needs no QR codes and no submission.

## Permissions

The basic operations on permissions of natural persons in the current context (grants and revocations are
asynchronous and return an operation reference):

```php
$reference = Ksef::grantPersonPermissions('Pesel', '15062788702', ['InvoiceRead', 'InvoiceWrite'], 'Accounting office', 'Adam', 'Abacki');
Ksef::permissionOperation($reference)->isSuccessful();   // 100 accepted, 200 done, 4xx/5xx failed

$page = Ksef::queryPersonPermissions(filters: ['permissionState' => 'Active']);   // PermissionPage, $page->hasMore
foreach ($page->permissions as $permission) {
    $permission->permissionScope;          // InvoiceRead, InvoiceWrite, Introspection, CredentialsRead, ...
    $permission->authorizedIdentifier;
}

Ksef::revokePermission($permission->id);
```

Persons identified by a certificate fingerprint need explicit `subjectDetails`. Permissions of entities, subunits,
EU entities and authorisations (self-billing, tax representatives) are not covered by the package.

## Testing your application

`Ksef::fake()` replaces KSeF responses with canned ones, so the real client, its encryption and its data objects run
in your tests without network access. The fake answers the whole authentication flow (challenge, token, status,
redeem), interactive and batch sessions, statuses, UPO, invoice download and queries, limits and permissions. It
publishes its own public key certificate, so the invoices you send can be decrypted and inspected. Assertions see only
requests sent to the KSeF API.

```php
use Beziworld\Ksef\Facades\Ksef;
use Beziworld\Ksef\Testing\KsefFake;

Ksef::fake();                                                                  // every invoice accepted as KsefFake::KSEF_NUMBER
Ksef::fake(['/sessions/*/invoices/*' => ['status' => ['code' => 450, 'description' => 'Błąd weryfikacji']]]);  // override any endpoint
Ksef::fake(['/invoices/ksef/*' => $xml]);                                      // a string is returned as XML

$this->post('/orders/7/invoice');

Ksef::assertInvoiceSent(fn (string $xml) => str_contains($xml, '<P_2>FV/7/2026</P_2>'));
Ksef::assertInvoiceDownloaded(KsefFake::KSEF_NUMBER);
Ksef::assertSent(fn (Illuminate\Http\Client\Request $request) => str_ends_with($request->url(), '/sessions/online'));
Ksef::assertNotSent(fn (Illuminate\Http\Client\Request $request) => str_contains($request->url(), '/sessions/batch'));
Ksef::assertSentCount(9);
Ksef::assertNothingSent();
Ksef::recorded();                                                              // Collection of the KSeF requests
```

## Reliability and diagnostics

- **Retries:** connection errors and 5xx responses of read-only requests are retried with an exponential delay
  (`KSEF_RETRY_ATTEMPTS=3`, `KSEF_RETRY_SLEEP=200` ms, `1` disables it): status and UPO polling, invoice downloads,
  metadata and permission queries, the challenge, public keys, authentication status and token refresh. Opening and
  closing sessions, sending invoices, uploading batch parts, redeeming tokens and granting or revoking permissions are
  never repeated, because a repeat could create a second session or invoice. HTTP 429 is not retried either:
  `ApiException::retryAfter()` tells how long KSeF asks to wait.
- **Logging:** set `KSEF_LOG_CHANNEL` to a log channel to record the method, URL, status and duration of every
  request. Bodies, headers, tokens and invoices are never logged, and signatures in upload URLs are masked.
- **Health check:** `php artisan ksef:ping` authenticates and reads the limits of the context (`GET /limits/context`).
- **About:** `php artisan about` shows the environment, the authentication method, whether credentials and the offline
  certificate are set, and the log channel.

## Errors

| Exception | When |
|---|---|
| `InvalidInvoice` | the invoice is incomplete or fails the XSD (`errors()` lists libxml messages) |
| `AuthenticationException` | the token is invalid, revoked or lacks permissions |
| `ApiException` | KSeF rejected a request: `exceptionCode()`, `httpStatus()`, `isRateLimited()`, `retryAfter()` |
| `InvalidConfiguration` | missing NIP or token, unknown environment |

KSeF enforces rate limits (HTTP 429 with `Retry-After`). In queued jobs, release the job after `retryAfter()` seconds.
After HTTP 401 the client forgets the cached tokens and repeats the request once with fresh ones.

## Security

- The KSeF token is a secret equivalent to a password: keep it in `.env` or a secrets manager, never in the repository.
- Access and refresh tokens are cached in the configured cache store; use a store that is not shared with untrusted code.
- The symmetric session key exists only in memory for the lifetime of the `OnlineSession` object.

## Development

```bash
composer install
composer ci   # pint --test, phpstan (level 8), pest
```

Tests validate the generated XML against the official FA(3) schema and run the whole authentication and session flow
against a faked API that decrypts the payloads with a test RSA key.

## Author

Created and maintained by **Kamil Ćwiertnia**, [beziworld.eu](https://beziworld.eu).

- E-mail: [biuro@beziworld.eu](mailto:biuro@beziworld.eu)
- Issues: [GitHub issues](https://github.com/beziworld/laravel-ksef/issues)

Need a KSeF integration for your ERP, shop or invoicing system? Get in touch through [beziworld.eu](https://beziworld.eu).

### Other packages by the author

[laravel-ifirma](https://github.com/beziworld/laravel-ifirma) ·
[laravel-fakturownia](https://github.com/beziworld/laravel-fakturownia) ·
[laravel-infakt](https://github.com/beziworld/laravel-infakt) ·
[laravel-wfirma](https://github.com/beziworld/laravel-wfirma) ·
[laravel-company-data](https://github.com/beziworld/laravel-company-data)

## License

MIT. See [LICENSE.md](LICENSE.md). The FA(3) XSD files in `resources/schema` are published by the Polish Ministry of
Finance. This package is not affiliated with the Ministry of Finance.
