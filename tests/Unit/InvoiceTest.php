<?php

declare(strict_types=1);

use Beziworld\Ksef\Exceptions\InvalidInvoice;
use Beziworld\Ksef\Fa3\Address;
use Beziworld\Ksef\Fa3\CorrectedInvoice;
use Beziworld\Ksef\Fa3\Invoice;
use Beziworld\Ksef\Fa3\Line;
use Beziworld\Ksef\Fa3\Party;
use Beziworld\Ksef\Fa3\PaymentMethod;
use Beziworld\Ksef\Fa3\VatRate;

function baseInvoice(string $number = 'FV/1/11/2026'): Invoice
{
    return Invoice::make($number)
        ->issuedAt('2026-11-04')
        ->createdAt('2026-11-04T10:00:00Z')
        ->seller(Party::company('526-104-08-28', 'Seller sp. z o.o.', Address::polish('ul. Kwiatowa 1', '00-001', 'Warszawa'), 'biuro@example.com', '+48 123 456 789'))
        ->buyer(Party::company('1234563218', 'Buyer S.A.', new Address('ul. Polna 1', '00-002 Warszawa')));
}

function xpathOf(string $xml): DOMXPath
{
    $dom = new DOMDocument();
    $dom->loadXML($xml);
    $xpath = new DOMXPath($dom);
    $xpath->registerNamespace('fa', Invoice::NAMESPACE);

    return $xpath;
}

function xmlValue(DOMXPath $xpath, string $path): string
{
    return (string) $xpath->evaluate('string(' . $path . ')');
}

it('builds a VAT invoice that validates against the FA(3) schema', function (): void {
    $xml = baseInvoice()
        ->soldAt('2026-11-03')
        ->placeOfIssue('Warszawa')
        ->addLine(new Line('Usługa programistyczna', 10, 150.0, VatRate::Rate23, 'godz.', 'GTU_12'))
        ->addLine(new Line('Książka', 2, 39.99, VatRate::Rate5))
        ->payment(PaymentMethod::Transfer, '2026-11-18', '73 1111 1111 1111 1111 1111 1111')
        ->validate('MyApp 1.0');

    $xpath = xpathOf($xml);

    expect(xmlValue($xpath, '/fa:Faktura/fa:Naglowek/fa:DataWytworzeniaFa'))->toBe('2026-11-04T10:00:00Z')
        ->and(xmlValue($xpath, '/fa:Faktura/fa:Naglowek/fa:SystemInfo'))->toBe('MyApp 1.0')
        ->and(xmlValue($xpath, '//fa:Podmiot1//fa:NIP'))->toBe('5261040828')
        ->and(xmlValue($xpath, '//fa:Podmiot1/fa:Adres/fa:AdresL2'))->toBe('00-001 Warszawa')
        ->and(xmlValue($xpath, '//fa:Podmiot1/fa:DaneKontaktowe/fa:Email'))->toBe('biuro@example.com')
        ->and(xmlValue($xpath, '//fa:Fa/fa:P_6'))->toBe('2026-11-03')
        ->and(xmlValue($xpath, '//fa:Fa/fa:P_13_1'))->toBe('1500.00')
        ->and(xmlValue($xpath, '//fa:Fa/fa:P_14_1'))->toBe('345.00')
        ->and(xmlValue($xpath, '//fa:Fa/fa:P_13_3'))->toBe('79.98')
        ->and(xmlValue($xpath, '//fa:Fa/fa:P_14_3'))->toBe('4.00')
        ->and(xmlValue($xpath, '//fa:Fa/fa:P_15'))->toBe('1928.98')
        ->and(xmlValue($xpath, '//fa:Fa/fa:RodzajFaktury'))->toBe('VAT')
        ->and(xmlValue($xpath, '//fa:FaWiersz[1]/fa:GTU'))->toBe('GTU_12')
        ->and(xmlValue($xpath, '//fa:FaWiersz[2]/fa:P_9A'))->toBe('39.99')
        ->and(xmlValue($xpath, '//fa:Platnosc/fa:FormaPlatnosci'))->toBe('6')
        ->and(xmlValue($xpath, '//fa:Platnosc/fa:RachunekBankowy/fa:NrRB'))->toBe('73111111111111111111111111');
});

it('issues an invoice to a consumer without a tax identifier', function (): void {
    $xml = Invoice::make('FV/2/11/2026')
        ->issuedAt('2026-11-04')
        ->seller(Party::company('5261040828', 'Seller', new Address('ul. Kwiatowa 1')))
        ->buyer(Party::consumer('Jan Kowalski', Address::polish('ul. Długa 5/3', '30-001', 'Kraków'), 'jan@example.com'))
        ->addLine(new Line('Kurs online', 1, 99.0, VatRate::Rate23))
        ->paid('2026-11-04')
        ->payment(PaymentMethod::Card)
        ->validate();

    $xpath = xpathOf($xml);

    expect(xmlValue($xpath, '//fa:Podmiot2//fa:BrakID'))->toBe('1')
        ->and(xmlValue($xpath, '//fa:Podmiot2/fa:JST'))->toBe('2')
        ->and(xmlValue($xpath, '//fa:Platnosc/fa:Zaplacono'))->toBe('1')
        ->and(xmlValue($xpath, '//fa:Platnosc/fa:DataZaplaty'))->toBe('2026-11-04');
});

it('supports EU and foreign buyers with zero rates and foreign currency', function (): void {
    $eu = baseInvoice()
        ->buyer(Party::euCompany('de', '123456789', 'Kunde GmbH', new Address('Hauptstraße 1, 10115 Berlin', countryCode: 'DE')))
        ->currency('EUR', 4.2512)
        ->addLine(new Line('Towar', 3, 100.0, VatRate::ZeroIntraCommunity))
        ->addLine(new Line('Usługa', 1, 200.0, VatRate::OutOfScopeServicesEu));

    $xpath = xpathOf($eu->validate());

    expect(xmlValue($xpath, '//fa:Podmiot2//fa:KodUE'))->toBe('DE')
        ->and(xmlValue($xpath, '//fa:Fa/fa:KodWaluty'))->toBe('EUR')
        ->and(xmlValue($xpath, '//fa:Fa/fa:P_13_6_2'))->toBe('300.00')
        ->and(xmlValue($xpath, '//fa:Fa/fa:P_13_9'))->toBe('200.00')
        ->and(xmlValue($xpath, '//fa:Fa/fa:P_15'))->toBe('500.00');

    $foreign = baseInvoice()
        ->buyer(Party::foreignCompany('us', '12-3456789', 'Client Inc.', new Address('1 Main St, New York', countryCode: 'US')))
        ->currency('USD', 4.0)
        ->addLine(new Line('Consulting', 1, 1000.0, VatRate::Rate23))
        ->addLine(new Line('Export goods', 1, 500.0, VatRate::ZeroExport));

    $xpath = xpathOf($foreign->validate());

    expect(xmlValue($xpath, '//fa:Podmiot2//fa:NrID'))->toBe('12-3456789')
        ->and(xmlValue($xpath, '//fa:Fa/fa:P_14_1W'))->toBe('920.00')
        ->and(xmlValue($xpath, '//fa:Fa/fa:P_13_6_3'))->toBe('500.00');
});

it('marks exempt and reverse-charge sales in the annotations', function (): void {
    $xpath = xpathOf(baseInvoice()
        ->addLine(new Line('Szkolenie', 1, 1000.0, VatRate::Exempt))
        ->addLine(new Line('Stal', 1, 5000.0, VatRate::ReverseCharge))
        ->validate());

    expect(xmlValue($xpath, '//fa:Fa/fa:P_13_7'))->toBe('1000.00')
        ->and(xmlValue($xpath, '//fa:Fa/fa:P_13_10'))->toBe('5000.00')
        ->and(xmlValue($xpath, '//fa:Adnotacje/fa:P_18'))->toBe('1')
        ->and(xmlValue($xpath, '//fa:Adnotacje/fa:Zwolnienie/fa:P_19'))->toBe('1')
        ->and($xpath->evaluate('count(//fa:Fa/fa:P_14_7)'))->toBe(0.0);
});

it('builds a correction with before and after lines and difference totals', function (): void {
    $invoice = baseInvoice('FK/1/11/2026')
        ->correcting(new CorrectedInvoice('FV/1/11/2026', '2026-11-01', '5261040828-20261101-0100A0B0C0D0-AB'), 'Rabat posprzedażowy')
        ->lines([
            new Line('Usługa', 10, 150.0, VatRate::Rate23, before: true),
            new Line('Usługa', 10, 120.0, VatRate::Rate23),
        ]);

    $xpath = xpathOf($invoice->validate());

    expect(xmlValue($xpath, '//fa:Fa/fa:RodzajFaktury'))->toBe('KOR')
        ->and(xmlValue($xpath, '//fa:Fa/fa:PrzyczynaKorekty'))->toBe('Rabat posprzedażowy')
        ->and(xmlValue($xpath, '//fa:DaneFaKorygowanej/fa:NrKSeFFaKorygowanej'))->toBe('5261040828-20261101-0100A0B0C0D0-AB')
        ->and(xmlValue($xpath, '//fa:FaWiersz[1]/fa:StanPrzed'))->toBe('1')
        ->and(xmlValue($xpath, '//fa:Fa/fa:P_13_1'))->toBe('-300.00')
        ->and(xmlValue($xpath, '//fa:Fa/fa:P_14_1'))->toBe('-69.00')
        ->and(xmlValue($xpath, '//fa:Fa/fa:P_15'))->toBe('-369.00')
        ->and($invoice->grossTotal())->toBe(-369.0);

    $outside = xpathOf(baseInvoice('FK/2/11/2026')
        ->correcting(new CorrectedInvoice('FV/9/2025', new DateTimeImmutable('2025-12-30')))
        ->addLine(new Line('Usługa', -1, 100.0, VatRate::Rate8))
        ->validate());

    expect(xmlValue($outside, '//fa:DaneFaKorygowanej/fa:NrKSeFN'))->toBe('1')
        ->and(xmlValue($outside, '//fa:DaneFaKorygowanej/fa:DataWystFaKorygowanej'))->toBe('2025-12-30');
});

it('formats quantities and unit prices with the precision allowed by the schema', function (): void {
    $xpath = xpathOf(baseInvoice()
        ->addLine(new Line('Paliwo', 12.345678, 5.12345678, VatRate::Rate8, 'l'))
        ->validate());

    expect(xmlValue($xpath, '//fa:FaWiersz/fa:P_8B'))->toBe('12.345678')
        ->and(xmlValue($xpath, '//fa:FaWiersz/fa:P_9A'))->toBe('5.12345678')
        ->and(xmlValue($xpath, '//fa:FaWiersz/fa:P_11'))->toBe('63.25');
});

it('rejects incomplete invoices', function (Closure $build, string $message): void {
    expect(fn() => $build()->toXml())->toThrow(InvalidInvoice::class, $message);
})->with([
    'no seller' => [fn() => Invoice::make('X')->buyer(Party::consumer('A', new Address('B')))->addLine(new Line('C', 1, 1.0, VatRate::Rate23)), 'seller'],
    'no buyer' => [fn() => Invoice::make('X')->seller(Party::company('5261040828', 'A', new Address('B')))->addLine(new Line('C', 1, 1.0, VatRate::Rate23)), 'buyer'],
    'no lines' => [fn() => baseInvoice(), 'lines'],
    'seller without NIP' => [fn() => baseInvoice()->seller(Party::consumer('A', new Address('B')))->addLine(new Line('C', 1, 1.0, VatRate::Rate23)), 'NIP'],
]);

it('reports schema violations with the libxml messages', function (): void {
    $invoice = baseInvoice()
        ->buyer(Party::company('123', 'Buyer', new Address('ul. Polna 1')))
        ->addLine(new Line('Usługa', 1, 10.0, VatRate::Rate23));

    try {
        $invoice->validate();
        $this->fail('The invoice should not validate.');
    } catch (InvalidInvoice $exception) {
        expect($exception->errors())->not->toBeEmpty()
            ->and($exception->getMessage())->toContain('NIP');
    }
});

it('exposes the number, issue date and seller NIP', function (): void {
    $invoice = baseInvoice();

    expect($invoice->number())->toBe('FV/1/11/2026')
        ->and($invoice->issueDate()->format('Y-m-d'))->toBe('2026-11-04')
        ->and($invoice->sellerNip())->toBe('5261040828');
});

it('maps every VAT rate to its summary field', function (VatRate $rate, string $field, bool $tax): void {
    expect($rate->summaryField())->toBe($field)
        ->and($rate->hasTaxAmount())->toBe($tax);
})->with([
    [VatRate::Rate23, '1', true],
    [VatRate::Rate22, '1', true],
    [VatRate::Rate8, '2', true],
    [VatRate::Rate7, '2', true],
    [VatRate::Rate5, '3', true],
    [VatRate::Rate4, '4', true],
    [VatRate::Rate3, '4', true],
    [VatRate::ZeroDomestic, '6_1', false],
    [VatRate::ZeroIntraCommunity, '6_2', false],
    [VatRate::ZeroExport, '6_3', false],
    [VatRate::Exempt, '7', false],
    [VatRate::OutOfScope, '8', false],
    [VatRate::OutOfScopeServicesEu, '9', false],
    [VatRate::ReverseCharge, '10', false],
]);
