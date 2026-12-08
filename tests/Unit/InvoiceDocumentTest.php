<?php

declare(strict_types=1);

use Beziworld\Ksef\Exceptions\InvalidInvoice;
use Beziworld\Ksef\Fa3\Address;
use Beziworld\Ksef\Fa3\CorrectedInvoice;
use Beziworld\Ksef\Fa3\Invoice;
use Beziworld\Ksef\Fa3\InvoiceDocument;
use Beziworld\Ksef\Fa3\Line;
use Beziworld\Ksef\Fa3\Party;
use Beziworld\Ksef\Fa3\PaymentMethod;
use Beziworld\Ksef\Fa3\VatRate;

/**
 * Sample FA(3) invoice published with the official KSeF client, with its placeholders filled in.
 */
function officialSampleInvoice(): string
{
    return str_replace(['#nip#', '#invoice_number#'], ['5265877635', '42'], (string) file_get_contents(__DIR__ . '/../Fixtures/invoice-template-fa-3.xml'));
}

it('parses the official FA(3) sample invoice', function (): void {
    $document = InvoiceDocument::fromXml(officialSampleInvoice(), '5265877635-20250901-0100A0B0C0D0-AB');

    expect($document->ksefNumber)->toBe('5265877635-20250901-0100A0B0C0D0-AB')
        ->and($document->formCode)->toBe('FA (3)')
        ->and($document->number)->toBe('FA/GRQMB-42/05/2025')
        ->and($document->type)->toBe('VAT')
        ->and($document->isCorrection())->toBeFalse()
        ->and($document->issueDate->format('Y-m-d'))->toBe('2025-09-01')
        ->and($document->saleDate)->toBeNull()
        ->and($document->placeOfIssue)->toBe('Warszawa')
        ->and($document->currency)->toBe('PLN')
        ->and($document->createdAt?->format('Y-m-d'))->toBe('2025-09-01')
        ->and($document->systemInfo)->toBe('SamploFaktur')
        ->and($document->seller->name)->toBe('Elektrownia S.A.')
        ->and($document->seller->identifierType)->toBe(Party::ID_NIP)
        ->and($document->seller->identifier)->toBe('5265877635')
        ->and($document->seller->address->line1)->toBe('ul. Kwiatowa 1 m. 2')
        ->and($document->seller->address->line2)->toBe('00-001 Warszawa')
        ->and($document->buyer->name)->toBe('F.H.U. Jan Kowalski')
        ->and($document->buyer->identifier)->toBe('1111111111')
        ->and($document->totals)->toBe(['P_13_1' => 43.6, 'P_14_1' => 10.03])
        ->and($document->grossTotal)->toBe(53.63)
        ->and($document->paymentMethod)->toBe(PaymentMethod::Transfer)
        ->and($document->dueDate?->format('Y-m-d'))->toBe('2026-03-15')
        ->and($document->bankAccount)->toBe('73111111111111111111111111')
        ->and($document->corrected)->toBeNull()
        ->and($document->lines)->toHaveCount(2)
        ->and($document->value('fa:Fa/fa:OkresFa/fa:P_6_Od'))->toBe('2026-01-01')
        ->and($document->value('fa:Fa/fa:DodatkowyOpis/fa:Klucz'))->toBe('Informacja o akcyzie')
        ->and($document->value('fa:Fa/fa:Brak'))->toBeNull();

    $line = $document->lines[1];

    expect($line->number)->toBe(2)
        ->and($line->name)->toBe('Razem za usługi dystrybucji')
        ->and($line->unit)->toBe('okres')
        ->and($line->quantity)->toBe(1.0)
        ->and($line->unitNetPrice)->toBe(25.6)
        ->and($line->netValue)->toBe(25.6)
        ->and($line->vatRate)->toBe(VatRate::Rate23)
        ->and($line->vatRateCode)->toBe('23')
        ->and($line->before)->toBeFalse();
});

it('reads back what the builder writes, including corrections and foreign buyers', function (): void {
    $xml = Invoice::make('KOR/1/11/2026')
        ->issuedAt('2026-11-04')
        ->correcting(new CorrectedInvoice('FV/1/11/2026', '2026-11-02', '5261040828-20261102-0100A0B0C0D0-AB'), 'Błędna cena')
        ->seller(Party::company('5261040828', 'Seller sp. z o.o.', new Address('ul. Kwiatowa 1', '00-001 Warszawa')))
        ->buyer(Party::euCompany('DE', '123456789', 'Käufer GmbH', new Address('Hauptstraße 1', '10115 Berlin', 'DE')))
        ->addLine(new Line('Usługa', 1, 120.0, VatRate::Rate23, before: true))
        ->addLine(new Line('Usługa', 2, 50.0, VatRate::Rate23))
        ->toXml();

    $document = InvoiceDocument::fromXml($xml);

    expect($document->isCorrection())->toBeTrue()
        ->and($document->ksefNumber)->toBeNull()
        ->and($document->corrected?->number)->toBe('FV/1/11/2026')
        ->and($document->corrected?->ksefNumber)->toBe('5261040828-20261102-0100A0B0C0D0-AB')
        ->and($document->correctionReason)->toBe('Błędna cena')
        ->and($document->buyer->identifierType)->toBe(Party::ID_EU_VAT)
        ->and($document->buyer->countryCode)->toBe('DE')
        ->and($document->buyer->identifier)->toBe('123456789')
        ->and($document->buyer->address->countryCode)->toBe('DE')
        ->and($document->lines[0]->before)->toBeTrue()
        ->and($document->lines[1]->quantity)->toBe(2.0)
        ->and($document->xml)->toBe($xml);
});

it('rejects documents that are not FA invoices', function (): void {
    expect(fn() => InvoiceDocument::fromXml('not xml'))->toThrow(InvalidInvoice::class, 'Faktura')
        ->and(fn() => InvoiceDocument::fromXml('<Faktura/>'))->toThrow(InvalidInvoice::class, 'Faktura')
        ->and(fn() => InvoiceDocument::fromXml('<Faktura xmlns="' . Invoice::NAMESPACE . '"><Fa/></Faktura>'))->toThrow(InvalidInvoice::class, 'P_2');
});
