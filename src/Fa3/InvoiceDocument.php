<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Fa3;

use Beziworld\Ksef\Exceptions\InvalidInvoice;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * Read-only view of an FA(3) invoice XML, for example one downloaded from KSeF.
 *
 * The most used fields are mapped to typed properties; any other element can
 * be read with value() and an XPath expression that uses the "fa" prefix for
 * the invoice namespace, e.g. value('fa:Fa/fa:OkresFa/fa:P_6_Od'). The
 * original XML is kept unchanged in $xml.
 */
final readonly class InvoiceDocument
{
    /**
     * @param list<InvoiceLine> $lines
     * @param array<string, float> $totals Summary amounts keyed by field name (P_13_1, P_14_1, P_14_1W, ...).
     */
    public function __construct(
        public string $xml,
        public ?string $ksefNumber,
        public ?string $formCode,
        public string $number,
        public string $type,
        public CarbonImmutable $issueDate,
        public ?CarbonImmutable $saleDate,
        public ?string $placeOfIssue,
        public string $currency,
        public Party $seller,
        public Party $buyer,
        public array $lines,
        public array $totals,
        public float $grossTotal,
        public ?PaymentMethod $paymentMethod,
        public ?CarbonImmutable $dueDate,
        public ?string $bankAccount,
        public ?CarbonImmutable $paidAt,
        public ?CorrectedInvoice $corrected,
        public ?string $correctionReason,
        public ?CarbonImmutable $createdAt,
        public ?string $systemInfo,
    ) {}

    /**
     * Parses an FA(3) invoice; $ksefNumber is stored when the invoice comes from KSeF.
     *
     * @throws InvalidInvoice When the XML cannot be parsed or lacks the invoice number, issue date or parties.
     */
    public static function fromXml(string $xml, ?string $ksefNumber = null): self
    {
        $xpath = self::xpath($xml);
        $text = static fn(string $path, ?DOMElement $context = null): ?string => self::text($xpath, $path, $context);
        $date = static fn(string $path): ?CarbonImmutable => ($value = $text($path)) !== null ? CarbonImmutable::parse($value) : null;

        $totals = [];

        foreach (self::elements($xpath, '/fa:Faktura/fa:Fa/*[starts-with(local-name(), "P_13_") or starts-with(local-name(), "P_14_")]') as $node) {
            if (is_numeric(trim($node->textContent))) {
                $totals[$node->localName] = (float) trim($node->textContent);
            }
        }

        $lines = [];

        foreach (self::elements($xpath, '/fa:Faktura/fa:Fa/fa:FaWiersz') as $index => $row) {
            $code = $text('fa:P_12', $row);
            $number = $text('fa:NrWierszaFa', $row);

            $lines[] = new InvoiceLine(
                number: $number !== null ? (int) $number : $index + 1,
                name: $text('fa:P_7', $row),
                unit: $text('fa:P_8A', $row),
                quantity: self::float($text('fa:P_8B', $row)),
                unitNetPrice: self::float($text('fa:P_9A', $row)),
                unitGrossPrice: self::float($text('fa:P_9B', $row)),
                netValue: self::float($text('fa:P_11', $row)),
                grossValue: self::float($text('fa:P_11A', $row)),
                vatRateCode: $code,
                vatRate: $code !== null ? VatRate::tryFrom($code) : null,
                gtu: $text('fa:GTU', $row),
                pkwiu: $text('fa:PKWiU', $row),
                gtin: $text('fa:GTIN', $row),
                before: $text('fa:StanPrzed', $row) === '1',
            );
        }

        $correctedNumber = $text('fa:Fa/fa:DaneFaKorygowanej/fa:NrFaKorygowanej');
        $correctedDate = $text('fa:Fa/fa:DaneFaKorygowanej/fa:DataWystFaKorygowanej');
        $method = $text('fa:Fa/fa:Platnosc/fa:FormaPlatnosci');

        return new self(
            xml: $xml,
            ksefNumber: $ksefNumber,
            formCode: $text('fa:Naglowek/fa:KodFormularza/@kodSystemowy'),
            number: $text('fa:Fa/fa:P_2') ?? throw InvalidInvoice::missing('invoice number (P_2)'),
            type: $text('fa:Fa/fa:RodzajFaktury') ?? 'VAT',
            issueDate: $date('fa:Fa/fa:P_1') ?? throw InvalidInvoice::missing('issue date (P_1)'),
            saleDate: $date('fa:Fa/fa:P_6'),
            placeOfIssue: $text('fa:Fa/fa:P_1M'),
            currency: $text('fa:Fa/fa:KodWaluty') ?? 'PLN',
            seller: self::party($xpath, 'fa:Podmiot1') ?? throw InvalidInvoice::missing('seller (Podmiot1)'),
            buyer: self::party($xpath, 'fa:Podmiot2') ?? throw InvalidInvoice::missing('buyer (Podmiot2)'),
            lines: $lines,
            totals: $totals,
            grossTotal: self::float($text('fa:Fa/fa:P_15')) ?? 0.0,
            paymentMethod: $method !== null && is_numeric($method) ? PaymentMethod::tryFrom((int) $method) : null,
            dueDate: $date('fa:Fa/fa:Platnosc/fa:TerminPlatnosci/fa:Termin'),
            bankAccount: $text('fa:Fa/fa:Platnosc/fa:RachunekBankowy/fa:NrRB'),
            paidAt: $date('fa:Fa/fa:Platnosc/fa:DataZaplaty'),
            corrected: $correctedNumber !== null && $correctedDate !== null
                ? new CorrectedInvoice($correctedNumber, CarbonImmutable::parse($correctedDate), $text('fa:Fa/fa:DaneFaKorygowanej/fa:NrKSeFFaKorygowanej'))
                : null,
            correctionReason: $text('fa:Fa/fa:PrzyczynaKorekty'),
            createdAt: $date('fa:Naglowek/fa:DataWytworzeniaFa'),
            systemInfo: $text('fa:Naglowek/fa:SystemInfo'),
        );
    }

    /**
     * Text of the first element matched by an XPath expression relative to the Faktura root.
     */
    public function value(string $path): ?string
    {
        return self::text(self::xpath($this->xml), $path);
    }

    public function isCorrection(): bool
    {
        return str_starts_with($this->type, 'KOR');
    }

    /**
     * @throws InvalidInvoice
     */
    private static function xpath(string $xml): DOMXPath
    {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);

        try {
            $loaded = $dom->loadXML($xml, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $root = $dom->documentElement;

        if (! $loaded || $root === null || $root->localName !== 'Faktura' || $root->namespaceURI === null) {
            throw new InvalidInvoice('The XML is not an FA invoice (no Faktura root element).');
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('fa', $root->namespaceURI);

        return $xpath;
    }

    private static function text(DOMXPath $xpath, string $path, ?DOMElement $context = null): ?string
    {
        $nodes = $xpath->query($path, $context ?? $xpath->document->documentElement);
        $node = $nodes !== false ? $nodes->item(0) : null;
        $value = $node instanceof DOMNode ? trim($node->textContent) : '';

        return $value !== '' ? $value : null;
    }

    private static function party(DOMXPath $xpath, string $path): ?Party
    {
        $element = self::elements($xpath, '/fa:Faktura/' . $path)[0] ?? null;

        if ($element === null) {
            return null;
        }

        $text = static fn(string $relative): ?string => self::text($xpath, $relative, $element);
        $name = $text('fa:DaneIdentyfikacyjne/fa:Nazwa') ?? '';
        $address = new Address(
            $text('fa:Adres/fa:AdresL1') ?? '',
            $text('fa:Adres/fa:AdresL2'),
            $text('fa:Adres/fa:KodKraju') ?? 'PL',
        );
        $email = $text('fa:DaneKontaktowe/fa:Email');
        $phone = $text('fa:DaneKontaktowe/fa:Telefon');

        return match (true) {
            ($nip = $text('fa:DaneIdentyfikacyjne/fa:NIP')) !== null => new Party($name, $address, Party::ID_NIP, $nip, null, $email, $phone),
            ($vat = $text('fa:DaneIdentyfikacyjne/fa:NrVatUE')) !== null => new Party($name, $address, Party::ID_EU_VAT, $vat, $text('fa:DaneIdentyfikacyjne/fa:KodUE'), $email, $phone),
            ($id = $text('fa:DaneIdentyfikacyjne/fa:NrID')) !== null => new Party($name, $address, Party::ID_FOREIGN, $id, $text('fa:DaneIdentyfikacyjne/fa:KodKraju'), $email, $phone),
            default => new Party($name, $address, Party::ID_NONE, null, null, $email, $phone),
        };
    }

    /**
     * @return list<DOMElement>
     */
    private static function elements(DOMXPath $xpath, string $path): array
    {
        $nodes = $xpath->query($path);
        $elements = [];

        foreach ($nodes !== false ? $nodes : [] as $node) {
            if ($node instanceof DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }

    private static function float(?string $value): ?float
    {
        return $value !== null && is_numeric($value) ? (float) $value : null;
    }
}
