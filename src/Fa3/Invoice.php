<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Fa3;

use Beziworld\Ksef\Exceptions\InvalidInvoice;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use DOMDocument;
use DOMElement;

/**
 * Fluent builder of FA(3) structured invoices (schema 1-0E).
 *
 * Covers the common cases: VAT invoices and corrections (KOR) sold to
 * companies or consumers, priced net, with any mix of VAT rates, optional
 * payment terms and foreign currency. Totals per rate are calculated from
 * the lines; VAT is rounded once per rate, as the VAT Act allows.
 */
final class Invoice
{
    public const string NAMESPACE = 'http://crd.gov.pl/wzor/2025/06/25/13775/';

    public const string SCHEMA = __DIR__ . '/../../resources/schema/FA3.xsd';

    private CarbonImmutable $issueDate;

    private ?CarbonImmutable $saleDate = null;

    private ?string $placeOfIssue = null;

    private ?Party $seller = null;

    private ?Party $buyer = null;

    /** @var list<Line> */
    private array $lines = [];

    private string $currency = 'PLN';

    private ?float $exchangeRate = null;

    private ?CarbonImmutable $dueDate = null;

    private ?PaymentMethod $paymentMethod = null;

    private ?string $bankAccount = null;

    private ?CarbonImmutable $paidAt = null;

    private ?CorrectedInvoice $corrected = null;

    private ?string $correctionReason = null;

    private ?CarbonImmutable $createdAt = null;

    public function __construct(private readonly string $number)
    {
        $this->issueDate = CarbonImmutable::today();
    }

    public static function make(string $number): self
    {
        return new self($number);
    }

    public function issuedAt(DateTimeInterface|string $date): self
    {
        $this->issueDate = self::date($date);

        return $this;
    }

    /**
     * Date of supply or of the completed service (P_6), when it differs from the issue date.
     */
    public function soldAt(DateTimeInterface|string $date): self
    {
        $this->saleDate = self::date($date);

        return $this;
    }

    public function placeOfIssue(string $place): self
    {
        $this->placeOfIssue = $place;

        return $this;
    }

    public function seller(Party $seller): self
    {
        $this->seller = $seller;

        return $this;
    }

    public function buyer(Party $buyer): self
    {
        $this->buyer = $buyer;

        return $this;
    }

    public function addLine(Line $line): self
    {
        $this->lines[] = $line;

        return $this;
    }

    /**
     * @param iterable<Line> $lines
     */
    public function lines(iterable $lines): self
    {
        foreach ($lines as $line) {
            $this->addLine($line);
        }

        return $this;
    }

    /**
     * Invoice currency; for a foreign currency pass the NBP rate used to convert VAT into PLN.
     */
    public function currency(string $code, ?float $exchangeRate = null): self
    {
        $this->currency = strtoupper($code);
        $this->exchangeRate = $exchangeRate;

        return $this;
    }

    public function payment(PaymentMethod $method, DateTimeInterface|string|null $dueDate = null, ?string $bankAccount = null): self
    {
        $this->paymentMethod = $method;
        $this->dueDate = $dueDate !== null ? self::date($dueDate) : null;
        $this->bankAccount = $bankAccount !== null ? (preg_replace('/[\s-]/', '', $bankAccount) ?? $bankAccount) : null;

        return $this;
    }

    public function paid(DateTimeInterface|string $date): self
    {
        $this->paidAt = self::date($date);

        return $this;
    }

    /**
     * Turns the invoice into a correction (KOR) of the given invoice.
     *
     * Add the lines before the correction with Line::$before set to true and
     * the lines after the correction as usual; the totals become differences.
     */
    public function correcting(CorrectedInvoice $invoice, ?string $reason = null): self
    {
        $this->corrected = $invoice;
        $this->correctionReason = $reason;

        return $this;
    }

    /**
     * Fixes the DataWytworzeniaFa timestamp, which otherwise is the current time.
     */
    public function createdAt(DateTimeInterface|string $timestamp): self
    {
        $this->createdAt = CarbonImmutable::parse($timestamp);

        return $this;
    }

    public function number(): string
    {
        return $this->number;
    }

    public function issueDate(): CarbonImmutable
    {
        return $this->issueDate;
    }

    public function sellerNip(): ?string
    {
        return $this->seller?->identifier;
    }

    /**
     * Net and VAT totals keyed by the P_13_x field name, signed for corrections.
     *
     * @return array<string, array{net: float, vat: float, rate: VatRate}>
     */
    public function totals(): array
    {
        $net = [];

        foreach ($this->lines as $line) {
            $key = 'P_13_' . $line->vatRate->summaryField();
            $net[$key] ??= ['net' => 0.0, 'vat' => 0.0, 'rate' => $line->vatRate];
            $net[$key]['net'] += $line->before ? -$line->netValue() : $line->netValue();

            // Rates sharing one summary field (e.g. 23 and 22) never mix on one invoice; the latest wins.
            $net[$key]['rate'] = $line->vatRate;
        }

        foreach ($net as $key => $sum) {
            $net[$key]['net'] = round($sum['net'], 2);
            $net[$key]['vat'] = round($sum['net'] * $sum['rate']->fraction(), 2);
        }

        return $net;
    }

    public function grossTotal(): float
    {
        return round(array_sum(array_map(static fn(array $sum): float => $sum['net'] + $sum['vat'], $this->totals())), 2);
    }

    public function toXml(string $systemInfo = 'Laravel KSeF'): string
    {
        $seller = $this->seller ?? throw InvalidInvoice::missing('seller');
        $buyer = $this->buyer ?? throw InvalidInvoice::missing('buyer');

        if ($seller->identifierType !== Party::ID_NIP || strlen((string) $seller->identifier) !== 10) {
            throw new InvalidInvoice('The seller must be identified by a 10-digit NIP.');
        }

        if ($this->lines === []) {
            throw InvalidInvoice::missing('lines');
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;
        $root = $dom->createElementNS(self::NAMESPACE, 'Faktura');
        $dom->appendChild($root);

        $header = $this->add($root, 'Naglowek');
        $this->add($header, 'KodFormularza', 'FA', ['kodSystemowy' => 'FA (3)', 'wersjaSchemy' => '1-0E']);
        $this->add($header, 'WariantFormularza', '3');
        $this->add($header, 'DataWytworzeniaFa', ($this->createdAt ?? CarbonImmutable::now())->utc()->format('Y-m-d\TH:i:s\Z'));
        $this->add($header, 'SystemInfo', mb_substr($systemInfo, 0, 256));

        $this->appendSeller($root, $seller);
        $this->appendBuyer($root, $buyer);
        $this->appendInvoice($root);

        return (string) $dom->saveXML();
    }

    /**
     * Validates the generated XML against the bundled FA(3) schema.
     *
     * @throws InvalidInvoice
     */
    public function validate(string $systemInfo = 'Laravel KSeF'): string
    {
        $xml = $this->toXml($systemInfo);
        self::validateXml($xml);

        return $xml;
    }

    /**
     * @throws InvalidInvoice
     */
    public static function validateXml(string $xml): void
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $dom = new DOMDocument();

            if (! $dom->loadXML($xml, LIBXML_NONET) || ! $dom->schemaValidate(self::SCHEMA)) {
                $errors = array_map(static fn(\LibXMLError $error): string => trim($error->message), libxml_get_errors());

                throw InvalidInvoice::schema(array_values(array_unique($errors)));
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function appendSeller(DOMElement $root, Party $seller): void
    {
        $element = $this->add($root, 'Podmiot1');
        $identification = $this->add($element, 'DaneIdentyfikacyjne');
        $this->add($identification, 'NIP', (string) $seller->identifier);
        $this->add($identification, 'Nazwa', $seller->name);
        $this->appendAddress($element, $seller->address);
        $this->appendContact($element, $seller);
    }

    private function appendBuyer(DOMElement $root, Party $buyer): void
    {
        $element = $this->add($root, 'Podmiot2');
        $identification = $this->add($element, 'DaneIdentyfikacyjne');

        match ($buyer->identifierType) {
            Party::ID_NIP => $this->add($identification, 'NIP', (string) $buyer->identifier),
            Party::ID_EU_VAT => [
                $this->add($identification, 'KodUE', (string) $buyer->countryCode),
                $this->add($identification, 'NrVatUE', (string) $buyer->identifier),
            ],
            Party::ID_FOREIGN => [
                $buyer->countryCode !== null ? $this->add($identification, 'KodKraju', $buyer->countryCode) : null,
                $this->add($identification, 'NrID', (string) $buyer->identifier),
            ],
            default => $this->add($identification, 'BrakID', '1'),
        };

        $this->add($identification, 'Nazwa', $buyer->name);
        $this->appendAddress($element, $buyer->address);
        $this->appendContact($element, $buyer);
        $this->add($element, 'JST', '2');
        $this->add($element, 'GV', '2');
    }

    private function appendAddress(DOMElement $parent, Address $address): void
    {
        $element = $this->add($parent, 'Adres');
        $this->add($element, 'KodKraju', $address->countryCode);
        $this->add($element, 'AdresL1', $address->line1);

        if ($address->line2 !== null && $address->line2 !== '') {
            $this->add($element, 'AdresL2', $address->line2);
        }
    }

    private function appendContact(DOMElement $parent, Party $party): void
    {
        if ($party->email === null && $party->phone === null) {
            return;
        }

        $contact = $this->add($parent, 'DaneKontaktowe');

        if ($party->email !== null) {
            $this->add($contact, 'Email', $party->email);
        }

        if ($party->phone !== null) {
            $this->add($contact, 'Telefon', $party->phone);
        }
    }

    private function appendInvoice(DOMElement $root): void
    {
        $fa = $this->add($root, 'Fa');
        $this->add($fa, 'KodWaluty', $this->currency);
        $this->add($fa, 'P_1', $this->issueDate->format('Y-m-d'));

        if ($this->placeOfIssue !== null) {
            $this->add($fa, 'P_1M', $this->placeOfIssue);
        }

        $this->add($fa, 'P_2', $this->number);

        if ($this->saleDate !== null) {
            $this->add($fa, 'P_6', $this->saleDate->format('Y-m-d'));
        }

        $totals = $this->totals();
        $exchangeRate = $this->currency !== 'PLN' ? $this->exchangeRate : null;

        foreach (['1', '2', '3', '4', '6_1', '6_2', '6_3', '7', '8', '9', '10'] as $field) {
            $sum = $totals['P_13_' . $field] ?? null;

            if ($sum === null) {
                continue;
            }

            $this->add($fa, 'P_13_' . $field, self::amount($sum['net']));

            if ($sum['rate']->hasTaxAmount()) {
                $this->add($fa, 'P_14_' . $field, self::amount($sum['vat']));

                if ($exchangeRate !== null) {
                    $this->add($fa, 'P_14_' . $field . 'W', self::amount($sum['vat'] * $exchangeRate));
                }
            }
        }

        $this->add($fa, 'P_15', self::amount($this->grossTotal()));
        $this->appendAnnotations($fa, $totals);
        $this->add($fa, 'RodzajFaktury', $this->corrected !== null ? 'KOR' : 'VAT');

        if ($this->corrected !== null) {
            if ($this->correctionReason !== null) {
                $this->add($fa, 'PrzyczynaKorekty', $this->correctionReason);
            }

            $data = $this->add($fa, 'DaneFaKorygowanej');
            $this->add($data, 'DataWystFaKorygowanej', self::date($this->corrected->issueDate)->format('Y-m-d'));
            $this->add($data, 'NrFaKorygowanej', $this->corrected->number);

            if ($this->corrected->ksefNumber !== null) {
                $this->add($data, 'NrKSeF', '1');
                $this->add($data, 'NrKSeFFaKorygowanej', $this->corrected->ksefNumber);
            } else {
                $this->add($data, 'NrKSeFN', '1');
            }
        }

        foreach ($this->lines as $index => $line) {
            $this->appendLine($fa, $index + 1, $line);
        }

        $this->appendPayment($fa);
    }

    /**
     * @param array<string, array{net: float, vat: float, rate: VatRate}> $totals
     */
    private function appendAnnotations(DOMElement $fa, array $totals): void
    {
        $annotations = $this->add($fa, 'Adnotacje');
        $this->add($annotations, 'P_16', '2');
        $this->add($annotations, 'P_17', '2');
        $this->add($annotations, 'P_18', isset($totals['P_13_10']) ? '1' : '2');
        $this->add($annotations, 'P_18A', '2');

        $exemption = $this->add($annotations, 'Zwolnienie');

        if (isset($totals['P_13_7'])) {
            $this->add($exemption, 'P_19', '1');
            $this->add($exemption, 'P_19A', 'art. 43 ust. 1 ustawy o VAT');
        } else {
            $this->add($exemption, 'P_19N', '1');
        }

        $this->add($this->add($annotations, 'NoweSrodkiTransportu'), 'P_22N', '1');
        $this->add($annotations, 'P_23', '2');
        $this->add($this->add($annotations, 'PMarzy'), 'P_PMarzyN', '1');
    }

    private function appendLine(DOMElement $fa, int $number, Line $line): void
    {
        $row = $this->add($fa, 'FaWiersz');
        $this->add($row, 'NrWierszaFa', (string) $number);
        $this->add($row, 'P_7', $line->name);

        if ($line->gtin !== null) {
            $this->add($row, 'GTIN', $line->gtin);
        }

        if ($line->pkwiu !== null) {
            $this->add($row, 'PKWiU', $line->pkwiu);
        }

        $this->add($row, 'P_8A', $line->unit);
        $this->add($row, 'P_8B', self::decimal($line->quantity, 6));
        $this->add($row, 'P_9A', self::decimal($line->unitNetPrice, 8));
        $this->add($row, 'P_11', self::amount($line->netValue()));
        $this->add($row, 'P_12', $line->vatRate->value);

        if ($line->gtu !== null) {
            $this->add($row, 'GTU', $line->gtu);
        }

        if ($line->before) {
            $this->add($row, 'StanPrzed', '1');
        }
    }

    private function appendPayment(DOMElement $fa): void
    {
        if ($this->paymentMethod === null && $this->paidAt === null) {
            return;
        }

        $payment = $this->add($fa, 'Platnosc');

        if ($this->paidAt !== null) {
            $this->add($payment, 'Zaplacono', '1');
            $this->add($payment, 'DataZaplaty', $this->paidAt->format('Y-m-d'));
        }

        if ($this->dueDate !== null) {
            $this->add($this->add($payment, 'TerminPlatnosci'), 'Termin', $this->dueDate->format('Y-m-d'));
        }

        if ($this->paymentMethod !== null) {
            $this->add($payment, 'FormaPlatnosci', (string) $this->paymentMethod->value);
        }

        if ($this->bankAccount !== null) {
            $this->add($this->add($payment, 'RachunekBankowy'), 'NrRB', $this->bankAccount);
        }
    }

    /**
     * @param array<string, string> $attributes
     */
    private function add(DOMElement $parent, string $name, ?string $value = null, array $attributes = []): DOMElement
    {
        $document = $parent->ownerDocument ?? throw new InvalidInvoice('Detached XML element.');
        $element = $document->createElementNS(self::NAMESPACE, $name);

        if ($value !== null) {
            $element->appendChild($document->createTextNode($value));
        }

        foreach ($attributes as $attribute => $attributeValue) {
            $element->setAttribute($attribute, $attributeValue);
        }

        $parent->appendChild($element);

        return $element;
    }

    private static function date(DateTimeInterface|string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date)->startOfDay();
    }

    private static function amount(float $value): string
    {
        return number_format(round($value, 2), 2, '.', '');
    }

    /**
     * Formats a number with at least two and at most $precision decimal places.
     */
    private static function decimal(float $value, int $precision): string
    {
        $formatted = rtrim(number_format($value, $precision, '.', ''), '0');
        [$integer, $fraction] = explode('.', $formatted) + [1 => ''];

        return $integer . '.' . str_pad($fraction, 2, '0');
    }
}
