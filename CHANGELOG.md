# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.1.1] - 2026-12-08

### Fixed

- An unreadable offline certificate now raises `InvalidConfiguration` instead of a `ValueError` on systems with the sodium extension.

## [1.1.0] - 2026-12-08

### Added

- The public key identifier (`publicKeyId`) is sent with the encrypted token and session keys, so KSeF selects the right key during a key rotation.
- Authentication with a qualified certificate or a KSeF certificate: XAdES-signed `AuthTokenRequest` through the optional `beziworld/laravel-xades` package, plus `challenge()`, `authTokenRequest()` and `authenticateWithSignedRequest()` for external signing.
- Offline invoicing: `issueOffline()` with the certificate-signed KOD II link (`certificateVerificationUrl()`), `sendOffline()`, the `offline` flag of `send()` and `sendInvoice()`, and technical corrections with `hashOfCorrectedInvoice`.
- Batch sessions: `sendBatch()` (ZIP, parts of up to 100 MB, AES-256 encryption, upload), `session()`, `waitForSession()`, `sessionInvoices()` and the collective `sessionUpo()`.
- Read-only FA(3) parsing: `InvoiceDocument::fromXml()` and `invoiceDocument()`; `invoice()` still returns the XML string.
- Incremental download with the permanent storage high water mark: `InvoiceSync`, the `ksef:fetch-invoices` command and the `InvoiceReceived` event; `queryInvoices()` accepts `restrictToPermanentStorageHwmDate`, metadata carries `acquisitionDate` and `permanentStorageDate`.
- Permissions of natural persons: `grantPersonPermissions()`, `revokePermission()`, `queryPersonPermissions()` and `permissionOperation()`.
- `Ksef::fake()` test double with the full authentication, session, invoice, UPO and query flow, plus `assertSent()`, `assertNotSent()`, `assertSentCount()`, `assertNothingSent()`, `assertInvoiceSent()`, `assertInvoiceDownloaded()` and `recorded()`.
- Retries of read-only requests after connection errors and 5xx responses (`KSEF_RETRY_ATTEMPTS`, `KSEF_RETRY_SLEEP`); sending invoices and opening sessions are never repeated.
- Request logging to a configurable channel (`KSEF_LOG_CHANNEL`) without bodies, headers or tokens.
- `ksef:ping` command, `limits()` and a KSeF section in `php artisan about`.

## [1.0.0] - 2026-11-04

### Added

- Initial release.
