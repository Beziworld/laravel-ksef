<?php

declare(strict_types=1);

namespace Beziworld\Ksef;

use Beziworld\Ksef\Data\AccessTokens;
use Beziworld\Ksef\Data\BatchSession;
use Beziworld\Ksef\Data\InvoicePage;
use Beziworld\Ksef\Data\InvoiceStatus;
use Beziworld\Ksef\Data\OfflineInvoice;
use Beziworld\Ksef\Data\OnlineSession;
use Beziworld\Ksef\Data\PermissionOperationStatus;
use Beziworld\Ksef\Data\PermissionPage;
use Beziworld\Ksef\Data\SessionInvoice;
use Beziworld\Ksef\Data\SessionStatus;
use Beziworld\Ksef\Data\SubmittedInvoice;
use Beziworld\Ksef\Enums\OfflineMode;
use Beziworld\Ksef\Exceptions\ApiException;
use Beziworld\Ksef\Exceptions\AuthenticationException;
use Beziworld\Ksef\Exceptions\InvalidConfiguration;
use Beziworld\Ksef\Exceptions\KsefException;
use Beziworld\Ksef\Fa3\Invoice;
use Beziworld\Ksef\Fa3\InvoiceDocument;
use Beziworld\Ksef\Support\AuthTokenRequest;
use Beziworld\Ksef\Support\BatchPackage;
use Beziworld\Ksef\Support\Crypto;
use Beziworld\Ksef\Support\HttpLogger;
use Beziworld\Ksef\Support\OfflineCertificate;
use Beziworld\Ksef\Support\XadesSigner;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use DOMDocument;
use DOMXPath;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Sleep;
use Psr\Log\LoggerInterface;

/**
 * KSeF 2.0 API client.
 *
 * Authenticates with a KSeF token, caches the access and refresh tokens,
 * sends FA(3) invoices in encrypted interactive sessions and reads their
 * status, UPO and metadata.
 */
final class KsefClient
{
    public const string USAGE_TOKEN = 'KsefTokenEncryption';

    public const string USAGE_SYMMETRIC_KEY = 'SymmetricKeyEncryption';

    /**
     * Form code of FA(3) invoices sent in interactive and batch sessions.
     */
    public const array FORM_CODE = ['systemCode' => 'FA (3)', 'schemaVersion' => '1-0E', 'value' => 'FA'];

    /**
     * Timeout in seconds for uploading one batch part; KSeF allows 20 minutes per part.
     */
    private const int PART_UPLOAD_TIMEOUT = 1200;

    private ?AccessTokens $tokens = null;

    private ?OfflineCertificate $offlineCertificate = null;

    public function __construct(
        private readonly KsefConfig $config,
        private readonly HttpFactory $http,
        private readonly CacheFactory $cache,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    public function config(): KsefConfig
    {
        return $this->config;
    }

    /**
     * Sends one invoice in its own session, waits for the result and closes the session.
     *
     * The returned status carries the KSeF number when the invoice was accepted.
     */
    public function send(Invoice|string $invoice, bool $offline = false): InvoiceStatus
    {
        $session = $this->openSession();

        try {
            $submitted = $this->sendInvoice($session, $invoice, $offline);
        } finally {
            $this->closeSession($session);
        }

        return $this->waitForInvoice($submitted);
    }

    /**
     * Opens an interactive session for FA(3) invoices with a fresh AES-256 key.
     */
    public function openSession(): OnlineSession
    {
        $key = random_bytes(32);
        $iv = random_bytes(16);
        $data = $this->json(fn(): Response => $this->authorized()->post('/sessions/online', [
            'formCode' => self::FORM_CODE,
            'encryption' => $this->encryption($key, $iv),
        ]));

        return new OnlineSession(
            referenceNumber: self::string($data, 'referenceNumber') ?? throw new KsefException('KSeF returned no session reference number.'),
            validUntil: ($until = self::string($data, 'validUntil')) !== null ? CarbonImmutable::parse($until) : null,
            symmetricKey: $key,
            initializationVector: $iv,
        );
    }

    /**
     * Encrypts and sends an invoice in an open session; processing continues asynchronously.
     *
     * @param bool $offline Marks an invoice issued in offline mode (offline24, unavailability or emergency).
     * @param string|null $hashOfCorrectedInvoice Base64 SHA-256 of a rejected offline invoice that this
     *        document technically corrects; implies offline mode.
     */
    public function sendInvoice(OnlineSession $session, Invoice|string $invoice, bool $offline = false, ?string $hashOfCorrectedInvoice = null): SubmittedInvoice
    {
        $xml = $invoice instanceof Invoice ? $invoice->toXml($this->config->systemInfo) : $invoice;
        $encrypted = Crypto::aesEncrypt($xml, $session->symmetricKey, $session->initializationVector);
        $payload = [
            'invoiceHash' => Crypto::sha256($xml),
            'invoiceSize' => strlen($xml),
            'encryptedInvoiceHash' => Crypto::sha256($encrypted),
            'encryptedInvoiceSize' => strlen($encrypted),
            'encryptedInvoiceContent' => base64_encode($encrypted),
        ];

        if ($offline || $hashOfCorrectedInvoice !== null) {
            $payload['offlineMode'] = true;
        }

        if ($hashOfCorrectedInvoice !== null) {
            $payload['hashOfCorrectedInvoice'] = $hashOfCorrectedInvoice;
        }

        $data = $this->json(fn(): Response => $this->authorized()->post('/sessions/online/' . rawurlencode($session->referenceNumber) . '/invoices', $payload));

        return new SubmittedInvoice(
            $session->referenceNumber,
            self::string($data, 'referenceNumber') ?? throw new KsefException('KSeF returned no invoice reference number.'),
        );
    }

    public function closeSession(OnlineSession|string $session): void
    {
        $reference = $session instanceof OnlineSession ? $session->referenceNumber : $session;

        $this->ensureSuccessful(fn(): Response => $this->authorized()->post('/sessions/online/' . rawurlencode($reference) . '/close'));
    }

    /**
     * Sends invoices in a batch session: zips, splits and encrypts them, uploads the parts and closes the session.
     *
     * Processing continues asynchronously; follow it with waitForSession(),
     * then read the results with sessionInvoices() and the UPO with sessionUpo().
     *
     * @param BatchPackage|array<array-key, Invoice|string> $invoices Invoices or a prepared package; string keys name the files.
     * @param bool $offline Marks invoices issued in offline mode.
     */
    public function sendBatch(BatchPackage|array $invoices, bool $offline = false): BatchSession
    {
        $package = $invoices instanceof BatchPackage
            ? $invoices
            : BatchPackage::create(array_map(fn(Invoice|string $invoice): string => $invoice instanceof Invoice ? $invoice->toXml($this->config->systemInfo) : $invoice, $invoices));

        $payload = [
            'formCode' => self::FORM_CODE,
            'batchFile' => $package->batchFile(),
            'encryption' => $this->encryption($package->symmetricKey, $package->initializationVector),
        ];

        if ($offline) {
            $payload['offlineMode'] = true;
        }

        $data = $this->json(fn(): Response => $this->authorized()->post('/sessions/batch', $payload));
        $reference = self::string($data, 'referenceNumber') ?? throw new KsefException('KSeF returned no batch session reference number.');
        $requests = is_array($data['partUploadRequests'] ?? null) ? $data['partUploadRequests'] : [];

        foreach ($package->parts as $part) {
            $request = null;

            foreach ($requests as $candidate) {
                if (is_array($candidate) && (int) ($candidate['ordinalNumber'] ?? 0) === $part['ordinalNumber']) {
                    $request = $candidate;
                }
            }

            $this->uploadBatchPart($request ?? throw new KsefException(sprintf('KSeF returned no upload address for part %d.', $part['ordinalNumber'])), $part['content']);
        }

        $this->ensureSuccessful(fn(): Response => $this->authorized()->post('/sessions/batch/' . rawurlencode($reference) . '/close'));

        return new BatchSession($reference, count($package->parts), $package->invoiceHashes);
    }

    /**
     * Status of an interactive or batch session, with the invoice counters and the UPO references.
     */
    public function session(string $sessionReference): SessionStatus
    {
        return SessionStatus::fromArray($this->sessionStatus($sessionReference));
    }

    /**
     * Polls the session status until KSeF finishes processing it.
     *
     * @param int|null $attempts Number of polls, the configured polling attempts by default.
     * @throws ApiException When processing does not finish within the attempts.
     */
    public function waitForSession(BatchSession|string $session, ?int $attempts = null): SessionStatus
    {
        $reference = $session instanceof BatchSession ? $session->referenceNumber : $session;

        for ($attempt = 1; $attempt <= max(1, $attempts ?? $this->config->pollAttempts); $attempt++) {
            $status = $this->session($reference);

            if (! $status->isProcessing()) {
                return $status;
            }

            Sleep::usleep($this->config->pollIntervalMs * 1000);
        }

        throw ApiException::timeout('the session ' . $reference);
    }

    /**
     * Invoices processed in a session with their KSeF numbers or rejection reasons.
     *
     * @return list<SessionInvoice>
     */
    public function sessionInvoices(BatchSession|string $session, int $pageSize = 100): array
    {
        $reference = $session instanceof BatchSession ? $session->referenceNumber : $session;
        $invoices = [];
        $continuation = null;

        do {
            $data = $this->json(fn(): Response => $this->reading()
                ->withHeaders($continuation !== null ? ['x-continuation-token' => $continuation] : [])
                ->get('/sessions/' . rawurlencode($reference) . '/invoices', ['pageSize' => min(1000, max(10, $pageSize))]));

            foreach (is_array($data['invoices'] ?? null) ? $data['invoices'] : [] as $invoice) {
                if (is_array($invoice)) {
                    $invoices[] = SessionInvoice::fromArray($invoice);
                }
            }

            $continuation = self::string($data, 'continuationToken');
        } while ($continuation !== null);

        return $invoices;
    }

    /**
     * Collective UPO of a processed session, as XML; the references come from SessionStatus::$upoReferences.
     */
    public function sessionUpo(BatchSession|string $session, string $upoReference): string
    {
        $reference = $session instanceof BatchSession ? $session->referenceNumber : $session;

        return $this->ensureSuccessful(fn(): Response => $this->reading()->accept('application/xml')
            ->get('/sessions/' . rawurlencode($reference) . '/upo/' . rawurlencode($upoReference)))->body();
    }

    /**
     * @return array<array-key, mixed>
     */
    public function sessionStatus(string $sessionReference): array
    {
        return $this->json(fn(): Response => $this->reading()->get('/sessions/' . rawurlencode($sessionReference)));
    }

    public function invoiceStatus(SubmittedInvoice $invoice): InvoiceStatus
    {
        return InvoiceStatus::fromArray($this->json(fn(): Response => $this->reading()->get($this->invoicePath($invoice))));
    }

    /**
     * Polls the invoice status until KSeF finishes processing it.
     *
     * @throws ApiException When processing does not finish within the configured attempts.
     */
    public function waitForInvoice(SubmittedInvoice $invoice): InvoiceStatus
    {
        for ($attempt = 1; $attempt <= $this->config->pollAttempts; $attempt++) {
            $status = $this->invoiceStatus($invoice);

            if (! $status->isProcessing()) {
                return $status;
            }

            Sleep::usleep($this->config->pollIntervalMs * 1000);
        }

        throw ApiException::timeout('the invoice ' . $invoice->invoiceReferenceNumber);
    }

    /**
     * Official confirmation of receipt (UPO) of an accepted invoice, as XML.
     */
    public function upo(SubmittedInvoice $invoice): string
    {
        return $this->ensureSuccessful(fn(): Response => $this->reading()->accept('application/xml')->get($this->invoicePath($invoice) . '/upo'))->body();
    }

    /**
     * Downloads an invoice XML by its KSeF number.
     */
    public function invoice(string $ksefNumber): string
    {
        return $this->ensureSuccessful(fn(): Response => $this->reading()->accept('application/xml')->get('/invoices/ksef/' . rawurlencode($ksefNumber)))->body();
    }

    /**
     * Downloads an invoice by its KSeF number and parses it into a read-only FA(3) document.
     */
    public function invoiceDocument(string $ksefNumber): InvoiceDocument
    {
        return InvoiceDocument::fromXml($this->invoice($ksefNumber), $ksefNumber);
    }

    /**
     * Lists invoice metadata issued by the context (Subject1) or received by it (Subject2).
     *
     * @param 'Subject1'|'Subject2'|'Subject3'|'SubjectAuthorized' $subjectType
     * @param 'Issue'|'Invoicing'|'PermanentStorage' $dateType
     * @param array<string, mixed> $filters Additional query filters, e.g. ['currencyCodes' => ['EUR']].
     * @param bool $restrictToPermanentStorageHwmDate Limits a PermanentStorage query to the high water mark,
     *        below which the result is complete and final (incremental synchronisation).
     */
    public function queryInvoices(
        string $subjectType,
        DateTimeInterface|string $from,
        DateTimeInterface|string $to,
        string $dateType = 'Invoicing',
        int $pageOffset = 0,
        int $pageSize = 100,
        array $filters = [],
        bool $restrictToPermanentStorageHwmDate = false,
    ): InvoicePage {
        $query = http_build_query(['sortOrder' => 'Asc', 'pageOffset' => max(0, $pageOffset), 'pageSize' => min(250, max(10, $pageSize))]);

        return InvoicePage::fromArray($this->json(fn(): Response => $this->reading()->post('/invoices/query/metadata?' . $query, [
            'subjectType' => $subjectType,
            'dateRange' => [
                'dateType' => $dateType,
                'from' => CarbonImmutable::parse($from)->toIso8601String(),
                'to' => CarbonImmutable::parse($to)->toIso8601String(),
            ] + ($restrictToPermanentStorageHwmDate ? ['restrictToPermanentStorageHwmDate' => true] : []),
        ] + $filters)));
    }

    /**
     * Verification link encoded in the invoice QR code (KOD I) required on visualisations.
     */
    public function verificationUrl(Invoice|string $invoice): string
    {
        $xml = $invoice instanceof Invoice ? $invoice->toXml($this->config->systemInfo) : $invoice;
        [$nip, $issueDate] = self::sellerAndDate($xml);

        return sprintf(
            '%s/invoice/%s/%s/%s',
            $this->config->environment->qrUrl(),
            $nip,
            CarbonImmutable::parse($issueDate)->format('d-m-Y'),
            Crypto::base64Url(hash('sha256', $xml, true)),
        );
    }

    /**
     * Certificate link encoded in the second QR code (KOD II) of an invoice issued in offline mode.
     *
     * The link identifies the configured context (NIP), the seller, the KSeF
     * Offline certificate and the invoice hash, and is signed with the
     * certificate's private key.
     *
     * @param OfflineCertificate|null $certificate Defaults to the "offline_certificate" configuration.
     */
    public function certificateVerificationUrl(Invoice|string $invoice, ?OfflineCertificate $certificate = null): string
    {
        $xml = $invoice instanceof Invoice ? $invoice->toXml($this->config->systemInfo) : $invoice;
        $certificate ??= $this->offlineCertificate();
        [$sellerNip] = self::sellerAndDate($xml);

        $link = sprintf(
            '%s/certificate/Nip/%s/%s/%s/%s',
            $this->config->environment->qrUrl(),
            $this->config->nip,
            $sellerNip,
            $certificate->serialNumber(),
            Crypto::base64Url(hash('sha256', $xml, true)),
        );

        return $link . '/' . Crypto::base64Url($certificate->sign((string) preg_replace('#^https://#', '', $link)));
    }

    /**
     * Prepares an invoice issued in offline mode: the final XML with both QR code links.
     *
     * Hand the document to the buyer with KOD I (label "OFFLINE") and KOD II
     * (label "CERTYFIKAT"), keep the XML unchanged and submit it later with
     * sendOffline() within the deadline of the mode.
     */
    public function issueOffline(Invoice|string $invoice, OfflineMode $mode = OfflineMode::Offline24, ?OfflineCertificate $certificate = null): OfflineInvoice
    {
        $xml = $invoice instanceof Invoice ? $invoice->toXml($this->config->systemInfo) : $invoice;
        [$sellerNip, $issueDate] = self::sellerAndDate($xml);

        return new OfflineInvoice(
            xml: $xml,
            hash: Crypto::sha256($xml),
            sellerNip: $sellerNip,
            issueDate: CarbonImmutable::parse($issueDate),
            mode: $mode,
            verificationUrl: $this->verificationUrl($xml),
            certificateUrl: $this->certificateVerificationUrl($xml, $certificate),
        );
    }

    /**
     * Submits an invoice issued in offline mode and waits for its KSeF number.
     */
    public function sendOffline(OfflineInvoice|string $invoice): InvoiceStatus
    {
        return $this->send($invoice instanceof OfflineInvoice ? $invoice->xml : $invoice, offline: true);
    }

    /**
     * Limits of the current context (session sizes, invoice counts, tokens); a cheap authenticated read.
     *
     * @return array<array-key, mixed>
     */
    public function limits(): array
    {
        return $this->json(fn(): Response => $this->reading()->get('/limits/context'));
    }

    /**
     * Grants a natural person permissions in the current context; KSeF processes the grant asynchronously.
     *
     * Without $subjectDetails the person is described by the first and last
     * name (PersonByIdentifier, for NIP and PESEL). A person identified by a
     * certificate fingerprint needs explicit details, e.g.
     * ['subjectDetailsType' => 'PersonByFingerprintWithIdentifier', 'personByFpWithId' => [...]].
     *
     * @param 'Nip'|'Pesel'|'Fingerprint' $identifierType
     * @param list<string> $permissions E.g. InvoiceRead, InvoiceWrite, Introspection, CredentialsRead, CredentialsManage.
     * @param array<string, mixed>|null $subjectDetails
     * @return string Reference number of the operation, see permissionOperation().
     */
    public function grantPersonPermissions(
        string $identifierType,
        string $identifier,
        array $permissions,
        string $description,
        ?string $firstName = null,
        ?string $lastName = null,
        ?array $subjectDetails = null,
    ): string {
        if ($subjectDetails === null && ($firstName === null || $lastName === null)) {
            throw new KsefException('Granting permissions requires the first and last name of the person, or explicit subject details.');
        }

        $data = $this->json(fn(): Response => $this->authorized()->post('/permissions/persons/grants', [
            'subjectIdentifier' => ['type' => $identifierType, 'value' => $identifier],
            'permissions' => array_values(array_unique($permissions)),
            'description' => $description,
            'subjectDetails' => $subjectDetails ?? [
                'subjectDetailsType' => 'PersonByIdentifier',
                'personById' => ['firstName' => $firstName, 'lastName' => $lastName],
            ],
        ]));

        return self::string($data, 'referenceNumber') ?? throw new KsefException('KSeF returned no operation reference number.');
    }

    /**
     * Revokes a permission by the identifier from queryPersonPermissions(); KSeF processes it asynchronously.
     *
     * @return string Reference number of the operation, see permissionOperation().
     */
    public function revokePermission(string $permissionId): string
    {
        $data = $this->json(fn(): Response => $this->authorized()->delete('/permissions/common/grants/' . rawurlencode($permissionId)));

        return self::string($data, 'referenceNumber') ?? throw new KsefException('KSeF returned no operation reference number.');
    }

    /**
     * Lists permissions of natural persons in the current context.
     *
     * @param 'PermissionsGrantedInCurrentContext'|'PermissionsInCurrentContext' $queryType
     * @param array<string, mixed> $filters E.g. ['permissionTypes' => ['InvoiceRead'], 'permissionState' => 'Active'].
     */
    public function queryPersonPermissions(
        string $queryType = 'PermissionsGrantedInCurrentContext',
        array $filters = [],
        int $pageOffset = 0,
        int $pageSize = 100,
    ): PermissionPage {
        $query = http_build_query(['pageOffset' => max(0, $pageOffset), 'pageSize' => min(100, max(10, $pageSize))]);

        return PermissionPage::fromArray($this->json(fn(): Response => $this->reading()->post('/permissions/query/persons/grants?' . $query, ['queryType' => $queryType] + $filters)));
    }

    /**
     * Status of a permission grant or revocation (kept by KSeF for 30 days).
     */
    public function permissionOperation(string $referenceNumber): PermissionOperationStatus
    {
        return PermissionOperationStatus::fromArray($this->json(fn(): Response => $this->reading()->get('/permissions/operations/' . rawurlencode($referenceNumber))));
    }

    /**
     * Returns a valid access token, refreshing or re-authenticating when needed.
     */
    public function accessToken(): string
    {
        $tokens = $this->tokens ?? $this->cachedTokens();

        if ($tokens !== null && $tokens->accessValid()) {
            return ($this->tokens = $tokens)->accessToken;
        }

        if ($tokens !== null && $tokens->refreshValid()) {
            try {
                return $this->remember($this->refresh($tokens))->accessToken;
            } catch (ApiException) {
                // The refresh token was revoked; fall back to full authentication.
            }
        }

        return $this->remember($this->authenticate())->accessToken;
    }

    /**
     * Performs the full authentication (KSeF token or XAdES signature) and redeems the resulting tokens.
     */
    public function authenticate(): AccessTokens
    {
        if ($this->config->usesCertificate()) {
            $signer = $this->xadesSigner();
            $challenge = $this->challenge();

            return $this->completeAuthentication($this->submitSignedRequest($signer->sign($this->authTokenRequest($challenge['challenge']))));
        }

        $token = $this->config->token ?? throw InvalidConfiguration::missing('token', 'KSEF_TOKEN');
        $challenge = $this->challenge();
        $certificate = $this->certificate(self::USAGE_TOKEN);

        return $this->completeAuthentication($this->json(fn(): Response => $this->request()->post('/auth/ksef-token', [
            'challenge' => $challenge['challenge'],
            'contextIdentifier' => ['type' => 'Nip', 'value' => $this->config->nip],
            'encryptedToken' => base64_encode(Crypto::rsaEncrypt($certificate['certificate'], $token . '|' . $challenge['timestampMs'])),
        ] + self::publicKeyId($certificate))));
    }

    /**
     * Starts an authentication: the challenge (valid for 10 minutes) and its timestamp in milliseconds.
     *
     * @return array{challenge: string, timestampMs: string}
     */
    public function challenge(): array
    {
        $challenge = $this->json(fn(): Response => $this->retrying($this->request())->post('/auth/challenge'));

        return [
            'challenge' => self::string($challenge, 'challenge') ?? throw new KsefException('KSeF returned no authentication challenge.'),
            'timestampMs' => is_numeric($challenge['timestampMs'] ?? null)
                ? (string) $challenge['timestampMs']
                : (string) CarbonImmutable::parse(self::string($challenge, 'timestamp') ?? 'now')->getTimestampMs(),
        ];
    }

    /**
     * Unsigned AuthTokenRequest for the configured context, to be signed with XAdES.
     *
     * Use it with authenticateWithSignedRequest() when the signature is made
     * outside the application, e.g. by a hardware token or a signing service.
     */
    public function authTokenRequest(string $challenge): string
    {
        return AuthTokenRequest::xml($challenge, $this->config->nip, $this->config->subjectIdentifierType);
    }

    /**
     * Authenticates with an AuthTokenRequest signed elsewhere and caches the resulting tokens.
     */
    public function authenticateWithSignedRequest(string $signedXml): AccessTokens
    {
        return $this->remember($this->completeAuthentication($this->submitSignedRequest($signedXml)));
    }

    /**
     * Forgets the cached tokens, forcing authentication on the next call.
     */
    public function forgetTokens(): void
    {
        $this->tokens = null;
        $this->store()->forget($this->cacheKey('tokens'));
    }

    /**
     * Valid public key certificate published by KSeF for the given usage.
     *
     * @return array{certificate: string, publicKeyId: ?string}
     */
    public function certificate(string $usage): array
    {
        /** @var array<array-key, mixed> $certificates */
        $certificates = $this->store()->remember($this->cacheKey('certificates'), 3600, fn(): array => $this->json(fn(): Response => $this->retrying($this->request())->get('/security/public-key-certificates')));
        $now = CarbonImmutable::now();

        foreach ($certificates as $certificate) {
            if (! is_array($certificate) || ! is_string($certificate['certificate'] ?? null)) {
                continue;
            }

            $usages = is_array($certificate['usage'] ?? null) ? $certificate['usage'] : [];
            $from = self::string($certificate, 'validFrom');
            $to = self::string($certificate, 'validTo');

            if (in_array($usage, $usages, true)
                && ($from === null || CarbonImmutable::parse($from)->lessThanOrEqualTo($now))
                && ($to === null || CarbonImmutable::parse($to)->greaterThan($now))) {
                return ['certificate' => $certificate['certificate'], 'publicKeyId' => self::string($certificate, 'publicKeyId')];
            }
        }

        throw AuthenticationException::noCertificate($usage);
    }

    /**
     * Encryption section of a session request: the symmetric key encrypted with the KSeF public key.
     *
     * @return array<string, string>
     */
    private function encryption(#[\SensitiveParameter] string $key, string $iv): array
    {
        $certificate = $this->certificate(self::USAGE_SYMMETRIC_KEY);

        return [
            'encryptedSymmetricKey' => base64_encode(Crypto::rsaEncrypt($certificate['certificate'], $key)),
            'initializationVector' => base64_encode($iv),
        ] + self::publicKeyId($certificate);
    }

    /**
     * Identifier of the public key used for encryption, which lets KSeF pick the right key during a rotation.
     *
     * @param array{certificate: string, publicKeyId: ?string} $certificate
     * @return array<string, string>
     */
    private static function publicKeyId(array $certificate): array
    {
        return $certificate['publicKeyId'] !== null ? ['publicKeyId' => $certificate['publicKeyId']] : [];
    }

    /**
     * Sends a signed AuthTokenRequest to KSeF.
     *
     * @return array<array-key, mixed>
     */
    private function submitSignedRequest(string $xml): array
    {
        $query = $this->config->verifyCertificateChain ? '?verifyCertificateChain=true' : '';

        return $this->json(fn(): Response => $this->request()->withBody($xml, 'application/xml')->post('/auth/xades-signature' . $query));
    }

    /**
     * Waits for KSeF to accept the authentication and redeems the access and refresh tokens.
     *
     * @param array<array-key, mixed> $init Response of the request that started the authentication.
     */
    private function completeAuthentication(array $init): AccessTokens
    {
        $reference = self::string($init, 'referenceNumber') ?? throw new KsefException('KSeF returned no authentication reference number.');
        $authenticationToken = is_array($init['authenticationToken'] ?? null) ? self::string($init['authenticationToken'], 'token') : null;
        $authenticationToken ??= throw new KsefException('KSeF returned no authentication token.');

        $this->awaitAuthentication($reference, $authenticationToken);

        return AccessTokens::fromArray($this->json(fn(): Response => $this->request()->withToken($authenticationToken)->post('/auth/token/redeem')));
    }

    /**
     * Uploads one encrypted part to the address KSeF returned, without the access token.
     *
     * @param array<array-key, mixed> $request Element of partUploadRequests: method, url and headers.
     */
    private function uploadBatchPart(array $request, string $content): void
    {
        $url = self::string($request, 'url') ?? throw new KsefException('KSeF returned an upload request without a URL.');
        $headers = [];

        foreach (is_array($request['headers'] ?? null) ? $request['headers'] : [] as $name => $value) {
            if (is_string($name) && is_scalar($value)) {
                $headers[$name] = (string) $value;
            }
        }

        try {
            $response = $this->pending()
                ->timeout(max($this->config->timeout, self::PART_UPLOAD_TIMEOUT))
                ->withBody($content, $headers['Content-Type'] ?? $headers['content-type'] ?? 'application/octet-stream')
                ->withHeaders($headers)
                ->send(strtoupper(self::string($request, 'method') ?? 'PUT'), $url);
        } catch (ConnectionException $exception) {
            throw ApiException::transport($exception);
        }

        if (! $response->successful()) {
            $payload = $response->json();

            throw ApiException::fromResponse(is_array($payload) ? $payload : [], $response->status());
        }
    }

    private function offlineCertificate(): OfflineCertificate
    {
        return $this->offlineCertificate ??= OfflineCertificate::load(
            $this->config->offlineCertificatePath ?? throw InvalidConfiguration::missing('offline_certificate.path', 'KSEF_OFFLINE_CERTIFICATE_PATH'),
            $this->config->offlineCertificateKey,
            $this->config->offlineCertificatePassword,
        );
    }

    private function xadesSigner(): XadesSigner
    {
        if (! XadesSigner::available()) {
            throw InvalidConfiguration::xadesMissing();
        }

        return new XadesSigner(
            $this->config->certificatePath ?? throw InvalidConfiguration::missing('certificate.path', 'KSEF_CERTIFICATE_PATH'),
            $this->config->certificateKey,
            $this->config->certificatePassword,
        );
    }

    private function awaitAuthentication(string $reference, string $authenticationToken): void
    {
        for ($attempt = 1; $attempt <= $this->config->pollAttempts; $attempt++) {
            $data = $this->json(fn(): Response => $this->retrying($this->request())->withToken($authenticationToken)->get('/auth/' . rawurlencode($reference)));
            $status = is_array($data['status'] ?? null) ? $data['status'] : [];
            $code = is_numeric($status['code'] ?? null) ? (int) $status['code'] : 0;

            if ($code === 200) {
                return;
            }

            if ($code !== 100) {
                $details = is_array($status['details'] ?? null) ? implode('; ', array_filter($status['details'], is_string(...))) : '';
                $description = self::string($status, 'description');

                $reason = trim(($description ?? '') . ($details !== '' ? ' (' . $details . ')' : ''));

                throw AuthenticationException::failed($code, $reason !== '' ? $reason : null);
            }

            Sleep::usleep($this->config->pollIntervalMs * 1000);
        }

        throw AuthenticationException::timeout();
    }

    private function refresh(AccessTokens $tokens): AccessTokens
    {
        $data = $this->json(fn(): Response => $this->retrying($this->request())->withToken((string) $tokens->refreshToken)->post('/auth/token/refresh'), false);

        return AccessTokens::fromArray($data, $tokens);
    }

    private function remember(AccessTokens $tokens): AccessTokens
    {
        $this->tokens = $tokens;
        $expires = $tokens->refreshValidUntil ?? $tokens->accessValidUntil;
        $seconds = max(1, (int) CarbonImmutable::now()->diffInSeconds($expires, false));

        $this->store()->put($this->cacheKey('tokens'), $tokens->toArray(), $seconds);

        return $tokens;
    }

    private function cachedTokens(): ?AccessTokens
    {
        $cached = $this->store()->get($this->cacheKey('tokens'));

        return is_array($cached) ? AccessTokens::fromArray($cached) : null;
    }

    private function cacheKey(string $suffix): string
    {
        $scope = $suffix === 'certificates'
            ? $this->config->environment->value
            : $this->config->environment->value . ':' . $this->config->nip . ':' . substr(hash('sha256', $this->credential()), 0, 16);

        return $this->config->cachePrefix . ':' . $scope . ':' . $suffix;
    }

    /**
     * Identity of the configured credentials, which scopes the cached tokens.
     */
    private function credential(): string
    {
        return $this->config->usesCertificate()
            ? 'certificate:' . $this->config->certificatePath . ':' . $this->config->subjectIdentifierType
            : (string) $this->config->token;
    }

    private function store(): Repository
    {
        return $this->cache->store($this->config->cacheStore);
    }

    private function invoicePath(SubmittedInvoice $invoice): string
    {
        return '/sessions/' . rawurlencode($invoice->sessionReferenceNumber) . '/invoices/' . rawurlencode($invoice->invoiceReferenceNumber);
    }

    private function request(): PendingRequest
    {
        return $this->pending()->baseUrl($this->config->environment->apiUrl())
            ->acceptJson()
            ->asJson()
            ->timeout($this->config->timeout)
            ->withHeaders(['X-Error-Format' => 'problem-details']);
    }

    /**
     * Fresh request with the optional request logging.
     */
    private function pending(): PendingRequest
    {
        $request = $this->http->createPendingRequest();

        if ($this->logger !== null) {
            $request->withMiddleware(HttpLogger::middleware($this->logger, 'KSeF'));
        }

        return $request;
    }

    /**
     * Authorised request that is repeated after transient failures.
     *
     * Only reads use it: status and UPO polling, invoice downloads, metadata
     * and permission queries (read-only POST requests), plus the challenge,
     * public key, authentication status and token refresh requests. Opening
     * and closing sessions, sending invoices, uploading batch parts, redeeming
     * tokens and granting or revoking permissions are never repeated, because
     * KSeF documents no idempotency key for them and a repeat could create a
     * second session, invoice or operation.
     */
    private function reading(): PendingRequest
    {
        return $this->retrying($this->authorized());
    }

    private function retrying(PendingRequest $request): PendingRequest
    {
        return $this->config->retryPolicy()->apply($request);
    }

    private function authorized(): PendingRequest
    {
        return $this->request()->withToken($this->accessToken());
    }

    /**
     * @param Closure(): Response $request
     * @return array<array-key, mixed>
     */
    private function json(Closure $request, bool $retryUnauthorized = true): array
    {
        $data = $this->ensureSuccessful($request, $retryUnauthorized)->json();

        return is_array($data) ? $data : [];
    }

    /**
     * Executes a request and converts failures into ApiException.
     *
     * HTTP 401 means the cached access token was revoked or expired early; the
     * tokens are forgotten and the request is repeated once, which makes it
     * authenticate again. A rejected request was not processed, so repeating
     * it is safe even for non-idempotent calls.
     *
     * @param Closure(): Response $request
     */
    private function ensureSuccessful(Closure $request, bool $retryUnauthorized = true): Response
    {
        try {
            $response = $request();
        } catch (ConnectionException $exception) {
            throw ApiException::transport($exception);
        }

        if ($response->successful()) {
            return $response;
        }

        if ($response->status() === 401) {
            $this->forgetTokens();

            if ($retryUnauthorized) {
                return $this->ensureSuccessful($request, false);
            }
        }

        $payload = $response->json();
        $retryAfter = $response->header('Retry-After');

        throw ApiException::fromResponse(is_array($payload) ? $payload : [], $response->status(), is_numeric($retryAfter) ? (int) $retryAfter : null);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function sellerAndDate(string $xml): array
    {
        $dom = new DOMDocument();

        if (! @$dom->loadXML($xml, LIBXML_NONET)) {
            throw new KsefException('The invoice XML cannot be parsed.');
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('fa', Invoice::NAMESPACE);
        $nip = trim((string) $xpath->evaluate('string(/fa:Faktura/fa:Podmiot1/fa:DaneIdentyfikacyjne/fa:NIP)'));
        $date = trim((string) $xpath->evaluate('string(/fa:Faktura/fa:Fa/fa:P_1)'));

        if ($nip === '' || $date === '') {
            throw new KsefException('The invoice XML has no seller NIP or issue date.');
        }

        return [$nip, $date];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function string(array $data, string $key): ?string
    {
        return is_scalar($data[$key] ?? null) && (string) $data[$key] !== '' ? (string) $data[$key] : null;
    }
}
