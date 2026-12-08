# Laravel KSeF

[![tests](https://github.com/beziworld/laravel-ksef/actions/workflows/tests.yml/badge.svg)](https://github.com/beziworld/laravel-ksef/actions/workflows/tests.yml)
[![Latest Version](https://img.shields.io/packagist/v/beziworld/laravel-ksef.svg)](https://packagist.org/packages/beziworld/laravel-ksef)
[![License](https://img.shields.io/packagist/l/beziworld/laravel-ksef.svg)](LICENSE.md)

Klient KSeF 2.0 (Krajowy System e-Faktur) dla Laravela:

- uwierzytelnianie tokenem KSeF (RSA-OAEP SHA-256) lub podpisem XAdES (certyfikat kwalifikowany albo certyfikat KSeF), z cache i odświeżaniem tokenów dostępowych
- szyfrowane sesje interaktywne i wsadowe (AES-256-CBC), ze zbiorczym UPO
- generator faktur FA(3) walidowany oficjalnym schematem XSD dołączonym do pakietu
- status faktury, numer KSeF, UPO, pobieranie faktur (surowy XML albo sparsowany dokument FA(3)), wyszukiwanie metadanych i przyrostowe pobieranie faktur otrzymanych ze zdarzeniami
- link weryfikacyjny KOD I do kodu QR na wizualizacji faktury oraz tryb offline z podpisanym certyfikatem linkiem KOD II

[English documentation](README.md)

## Wymagania

PHP 8.3+, Laravel 12 lub 13, `ext-openssl`, `ext-dom`. Szyfrowanie RSA-OAEP z SHA-256 realizuje
[phpseclib](https://phpseclib.com), bo `openssl_public_encrypt()` w PHP obsługuje OAEP tylko z SHA-1, którego KSeF nie przyjmuje.

## Instalacja

```bash
composer require beziworld/laravel-ksef
php artisan vendor:publish --tag=ksef-config   # opcjonalnie
```

```dotenv
KSEF_ENVIRONMENT=test        # test | demo | production
KSEF_NIP=5261040828          # kontekst: podatnik, w imieniu którego działa aplikacja
KSEF_TOKEN=20251104-EC-...   # token KSeF z uprawnieniami InvoiceWrite / InvoiceRead
KSEF_SYSTEM_INFO="Mój ERP"   # zapisywane w nagłówku faktury (SystemInfo)
KSEF_CACHE_STORE=            # store cache na tokeny i certyfikaty, pusty = domyślny
```

Token generujesz w aplikacji KSeF wybranego środowiska (sekcja Tokeny). Środowisko TEST przyjmuje dane fikcyjne,
DEMO to przedprodukcja, a PRODUCTION wystawia faktury wywołujące skutki prawne.

### Uwierzytelnianie certyfikatem (XAdES)

Zamiast tokena KSeF aplikacja może podpisać żądanie uwierzytelnienia (`AuthTokenRequest`) certyfikatem kwalifikowanym
(osobistym lub pieczęcią firmową) albo certyfikatem KSeF typu Authentication. Podpis składa opcjonalny pakiet
[beziworld/laravel-xades](https://github.com/beziworld/laravel-xades):

```bash
composer require beziworld/laravel-xades
```

```dotenv
KSEF_AUTH_METHOD=certificate            # opcjonalnie: token | certificate (gdy ustawione oba, wygrywa token)
KSEF_CERTIFICATE_PATH=/secure/seal.p12  # plik PKCS#12 albo certyfikat PEM razem z KSEF_CERTIFICATE_KEY
KSEF_CERTIFICATE_PASSWORD=secret        # hasło PKCS#12 lub hasło klucza PEM
KSEF_CERTIFICATE_SUBJECT=certificateSubject   # albo certificateFingerprint
KSEF_VERIFY_CERTIFICATE_CHAIN=false     # tylko TEST: KSeF sprawdzi łańcuch certyfikatu samopodpisanego
```

Wtedy `Ksef::accessToken()` i pozostałe wywołania uwierzytelniają się podpisem XAdES-BES (otaczanym). Na DEMO
i produkcji KSeF sprawdza certyfikaty kwalifikowane przez OCSP/CRL, więc uwierzytelnianie może chwilę pozostawać
„w toku”; przy przekroczeniu czasu zwiększ `KSEF_POLL_ATTEMPTS`. Certyfikat KSeF jest weryfikowany od razu.

Gdy podpis powstaje poza aplikacją (karta kryptograficzna, usługa podpisu, Profil Zaufany), zbuduj i wyślij dokument
samodzielnie:

```php
$challenge = Ksef::challenge()['challenge'];
$xml = Ksef::authTokenRequest($challenge);          // niepodpisany AuthTokenRequest dla KSEF_NIP
$tokens = Ksef::authenticateWithSignedRequest($signedXml);
```

## Budowanie faktury FA(3)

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
    ->addLine(new Line('Wykonanie strony WWW', quantity: 1, unitNetPrice: 5000.00, vatRate: VatRate::Rate23, unit: 'usł.'))
    ->addLine(new Line('Książka', quantity: 2, unitNetPrice: 39.99, vatRate: VatRate::Rate5))
    ->payment(PaymentMethod::Transfer, dueDate: '2026-11-18', bankAccount: 'PL61 1090 1014 0000 0712 1981 2874');

$xml = $invoice->validate();   // XML FA(3) sprawdzony dołączonym schematem XSD
```

Generator liczy sumy P_13_x / P_14_x dla każdej stawki i kwotę brutto P_15; VAT zaokrągla raz na stawkę.

| Przypadek | Sposób |
|---|---|
| Konsument (bez NIP) | `Party::consumer('Jan Kowalski', $address)` |
| Firma z UE | `Party::euCompany('DE', '123456789', 'Kunde GmbH', $address)` i `VatRate::ZeroIntraCommunity` |
| Firma spoza UE | `Party::foreignCompany('US', '12-3456789', 'Client Inc.', $address)` i `VatRate::ZeroExport` |
| Waluta obca | `->currency('EUR', 4.2512)` dodaje VAT przeliczony na PLN (P_14_xW) |
| Zwolnienie / odwrotne obciążenie | `VatRate::Exempt` / `VatRate::ReverseCharge` (adnotacje ustawiane automatycznie) |
| Faktura zapłacona | `->paid('2026-11-04')` |
| GTU, PKWiU, GTIN | `new Line(..., gtu: 'GTU_12', pkwiu: '62.01.11.0', gtin: '5901234123457')` |

W FA(3) nie ma zwykłej stawki „0%”: użyj `ZeroDomestic` (0 KR), `ZeroIntraCommunity` (0 WDT) lub `ZeroExport` (0 EX).

### Faktura korygująca (KOR)

```php
use Beziworld\Ksef\Fa3\CorrectedInvoice;

$correction = Invoice::make('FK/1/11/2026')
    ->seller($seller)->buyer($buyer)
    ->correcting(new CorrectedInvoice('FV/12/11/2026', '2026-11-04', ksefNumber: '5261040828-20261104-0100A0B0C0D0-AB'), 'Rabat')
    ->addLine(new Line('Wykonanie strony WWW', 1, 5000.00, VatRate::Rate23, before: true))   // stan przed
    ->addLine(new Line('Wykonanie strony WWW', 1, 4500.00, VatRate::Rate23));                // stan po
```

Sumy korekty to różnice (tutaj -500,00 netto i -115,00 VAT).

## Wysyłka do KSeF

```php
use Beziworld\Ksef\Facades\Ksef;

$status = Ksef::send($invoice);   // otwiera sesję, wysyła, zamyka sesję i czeka na wynik

if ($status->isAccepted()) {
    $invoiceModel->update(['ksef_number' => $status->ksefNumber]);
} else {
    logger()->warning('KSeF odrzucił fakturę', ['code' => $status->code, 'details' => $status->details]);
}
```

`send()` przyjmuje obiekt `Invoice` albo gotowy XML FA(3), np. wygenerowany przez inny system.

Przy wielu fakturach użyj jednej sesji:

```php
$session = Ksef::openSession();

try {
    $submitted = collect($invoices)->map(fn (Invoice $invoice) => Ksef::sendInvoice($session, $invoice));
} finally {
    Ksef::closeSession($session);
}

foreach ($submitted as $item) {
    $status = Ksef::waitForInvoice($item);   // albo Ksef::invoiceStatus($item) w zadaniu kolejki
    $upo = $status->isAccepted() ? Ksef::upo($item) : null;
}
```

Zapisz `SubmittedInvoice::$sessionReferenceNumber` i `$invoiceReferenceNumber`, aby później odczytać status i UPO.
Kody statusu: 100/150 w trakcie, 200 przyjęta (nadany numer KSeF), 440 duplikat, 450 błąd semantyki.

## Sesje wsadowe

Wiele faktur szybciej trafi do KSeF w jednej sesji wsadowej. Pakiet pakuje je do ZIP, dzieli archiwum na części po
najwyżej 100 MB, szyfruje każdą część kluczem sesji, wysyła części (bez tokena dostępowego, zgodnie z wymaganiem KSeF)
i zamyka sesję. KSeF przetwarza ją asynchronicznie:

```php
$batch = Ksef::sendBatch(['FV-1-11-2026' => $xml1, 'FV-2-11-2026' => $invoice2]); // klucze tekstowe nazywają pliki

$status = Ksef::waitForSession($batch, attempts: 120);  // SessionStatus; przy dużych paczkach zwiększ liczbę prób
$status->successfulInvoiceCount;
$status->failedInvoiceCount;

foreach (Ksef::sessionInvoices($batch) as $result) {
    $result->invoiceFileName;      // FV-1-11-2026.xml
    $result->ksefNumber;           // null, gdy faktura została odrzucona
    $result->status->description;  // przyczyna odrzucenia
}

$upo = Ksef::sessionUpo($batch, $status->upoReferences[0]);  // zbiorcze UPO (XML)
```

`$batch->invoiceHashes` mapuje nazwy plików na skróty SHA-256 faktur. Paczka mieści najwyżej 50 części i 5 GB;
większe zbiory trzeba podzielić na kilka sesji. Dla faktur wystawionych offline przekaż `offline: true`.
`Ksef::session($reference)` odczytuje status dowolnej sesji interaktywnej lub wsadowej.

## Faktury otrzymane i pobieranie

```php
$page = Ksef::queryInvoices('Subject2', now()->startOfMonth(), now());   // Subject1 = wystawione, Subject2 = otrzymane

foreach ($page->invoices as $meta) {
    $xml = Ksef::invoice($meta->ksefNumber);
}
```

`InvoicePage::$hasMore` mówi, czy pobrać kolejną stronę (`pageOffset`); `isTruncated` oznacza limit wyników KSeF,
więc zawęź zakres dat.

### Odczyt faktur FA(3)

`Ksef::invoice()` zwraca XML dokładnie w postaci zapisanej w KSeF. `Ksef::invoiceDocument()` pobiera go i zamienia na
obiekt `InvoiceDocument` tylko do odczytu; `InvoiceDocument::fromXml()` parsuje XML z dowolnego innego źródła:

```php
use Beziworld\Ksef\Fa3\InvoiceDocument;

$document = Ksef::invoiceDocument($meta->ksefNumber);   // albo InvoiceDocument::fromXml($xml, $ksefNumber)

$document->number;                     // P_2
$document->issueDate;                  // CarbonImmutable
$document->seller->identifier;         // NIP; sprzedawca i nabywca to obiekty Fa3\Party
$document->buyer->name;
$document->grossTotal;                 // P_15
$document->totals;                     // ['P_13_1' => 43.6, 'P_14_1' => 10.03, ...]
$document->lines[0]->vatRate;          // Fa3\VatRate, a także name, quantity, unitNetPrice, netValue, ...
$document->paymentMethod;              // Fa3\PaymentMethod, z dueDate i bankAccount
$document->corrected;                  // Fa3\CorrectedInvoice dla korekt (isCorrection())
$document->value('fa:Fa/fa:OkresFa/fa:P_6_Od');   // dowolny inny element, "fa" to przestrzeń nazw FA(3)
```

### Przyrostowe pobieranie faktur otrzymanych

`ksef:fetch-invoices` pobiera faktury zapisane w KSeF od poprzedniego uruchomienia i dla każdej wysyła zdarzenie
`InvoiceReceived`. Wyszukuje po dacie trwałego zapisu ograniczonej do znacznika HWM (high water mark), poniżej którego
KSeF gwarantuje kompletność listy, a pozycję zapisuje w cache po każdej fakturze:

```php
// routes/console.php
Schedule::command('ksef:fetch-invoices --limit=50')->everyFifteenMinutes()->withoutOverlapping();

// listener
use Beziworld\Ksef\Events\InvoiceReceived;

Event::listen(function (InvoiceReceived $event): void {
    PurchaseInvoice::firstOrCreate(
        ['ksef_number' => $event->metadata->ksefNumber],   // deduplikacja: faktura może przyjść dwa razy
        ['xml' => $event->xml, 'gross' => $event->document()->grossTotal],
    );
});
```

Opcje: `--subject=Subject1` czyta faktury wystawione (domyślnie `Subject2`, otrzymane), `--since=2026-11-01` nadpisuje
zapisaną pozycję, `--reset` ją kasuje, `--limit` ogranicza liczbę pobrań. Pierwsze uruchomienie czyta ostatnie 30 dni.
KSeF pozwala na 20 zapytań o metadane i 64 pobrania faktur na godzinę; po HTTP 429 komenda kończy pracę, zachowuje
pozycję, a kolejne uruchomienie kontynuuje. Ta sama logika jest dostępna jako
`app(Beziworld\Ksef\InvoiceSync::class)->fetch()`. Przy bardzo dużych wolumenach KSeF zaleca eksport faktur, którego
pakiet nie obsługuje.

## Kod QR (KOD I)

Każda wizualizacja faktury (PDF, wydruk) musi zawierać kod QR z linkiem weryfikacyjnym:

```php
$url = Ksef::verificationUrl($xml);
// https://qr.ksef.mf.gov.pl/invoice/5261040828/04-11-2026/<base64url(sha256(xml))>
```

Przekaż dokładnie ten XML, który trafił do KSeF, bo link zawiera jego skrót SHA-256. Kod QR wygenerujesz dowolną
biblioteką (np. `simplesoftwareio/simple-qrcode`), a pod nim umieść numer KSeF.

## Tryb offline (KOD II)

Gdy faktura powstaje poza KSeF (offline24 z wyboru podatnika, w czasie ogłoszonej niedostępności KSeF lub w trybie
awaryjnym), nabywca otrzymuje ją z dwoma kodami QR, a do KSeF trafia później. KOD II to link podpisany certyfikatem
KSeF typu **Offline** (certyfikatu typu Authentication nie wolno do tego używać):

```dotenv
KSEF_OFFLINE_CERTIFICATE_PATH=/secure/ksef-offline.p12   # albo certyfikat PEM razem z KSEF_OFFLINE_CERTIFICATE_KEY
KSEF_OFFLINE_CERTIFICATE_PASSWORD=secret
```

```php
use Beziworld\Ksef\Data\OfflineInvoice;
use Beziworld\Ksef\Enums\OfflineMode;

$offline = Ksef::issueOffline($invoice, OfflineMode::Offline24);

$offline->xml;              // zapisz bez zmian: oba linki zawierają jego skrót
$offline->verificationUrl;  // KOD I, z etykietą OfflineInvoice::LABEL_OFFLINE ("OFFLINE")
$offline->certificateUrl;   // KOD II, z etykietą OfflineInvoice::LABEL_CERTIFICATE ("CERTYFIKAT")

// Później, w terminie właściwym dla trybu:
$status = Ksef::sendOffline($offline);   // albo Ksef::sendOffline($zapisanyXml)
$status->ksefNumber;
```

`Ksef::send($xml, offline: true)` i `Ksef::sendInvoice($session, $xml, offline: true)` oznaczają dowolną fakturę jako
wystawioną offline. Odrzuconą fakturę offline zastępuje korekta techniczna wysłana przez
`Ksef::sendInvoice($session, $poprawionyXml, hashOfCorrectedInvoice: $odrzucona->hash)`.

Pakiet nie wylicza terminów wysyłki: faktury offline24 i z okresu niedostępności trzeba przesłać najpóźniej
następnego dnia roboczego (po dniu wystawienia albo po zakończeniu niedostępności), a faktury z trybu awaryjnego
w ciągu 7 dni roboczych od zakończenia awarii. Przy awarii całkowitej nie ma kodów QR ani wysyłki.

## Uprawnienia

Podstawowe operacje na uprawnieniach osób fizycznych w bieżącym kontekście (nadanie i odebranie są asynchroniczne
i zwracają numer referencyjny operacji):

```php
$reference = Ksef::grantPersonPermissions('Pesel', '15062788702', ['InvoiceRead', 'InvoiceWrite'], 'Biuro rachunkowe', 'Adam', 'Abacki');
Ksef::permissionOperation($reference)->isSuccessful();   // 100 przyjęta, 200 wykonana, 4xx/5xx błąd

$page = Ksef::queryPersonPermissions(filters: ['permissionState' => 'Active']);   // PermissionPage, $page->hasMore
foreach ($page->permissions as $permission) {
    $permission->permissionScope;          // InvoiceRead, InvoiceWrite, Introspection, CredentialsRead, ...
    $permission->authorizedIdentifier;
}

Ksef::revokePermission($permission->id);
```

Osoby identyfikowane odciskiem certyfikatu wymagają jawnego `subjectDetails`. Uprawnienia podmiotów, jednostek
podrzędnych, podmiotów unijnych i uprawnienia podmiotowe (samofakturowanie, przedstawiciel podatkowy) nie są
obsługiwane przez pakiet.

## Testy w aplikacji

`Ksef::fake()` podmienia odpowiedzi KSeF na przygotowane, więc w testach działa prawdziwy klient, jego szyfrowanie
i obiekty danych, bez dostępu do sieci. Atrapa obsługuje cały proces uwierzytelnienia (challenge, token, status,
redeem), sesje interaktywne i wsadowe, statusy, UPO, pobieranie i wyszukiwanie faktur, limity oraz uprawnienia.
Publikuje własny certyfikat klucza publicznego, dzięki czemu wysłane faktury można odszyfrować i sprawdzić. Asercje
widzą wyłącznie żądania wysłane do API KSeF.

```php
use Beziworld\Ksef\Facades\Ksef;
use Beziworld\Ksef\Testing\KsefFake;

Ksef::fake();                                                                  // każda faktura przyjęta jako KsefFake::KSEF_NUMBER
Ksef::fake(['/sessions/*/invoices/*' => ['status' => ['code' => 450, 'description' => 'Błąd weryfikacji']]]);  // nadpisanie dowolnego endpointu
Ksef::fake(['/invoices/ksef/*' => $xml]);                                      // tekst jest zwracany jako XML

$this->post('/orders/7/invoice');

Ksef::assertInvoiceSent(fn (string $xml) => str_contains($xml, '<P_2>FV/7/2026</P_2>'));
Ksef::assertInvoiceDownloaded(KsefFake::KSEF_NUMBER);
Ksef::assertSent(fn (Illuminate\Http\Client\Request $request) => str_ends_with($request->url(), '/sessions/online'));
Ksef::assertNotSent(fn (Illuminate\Http\Client\Request $request) => str_contains($request->url(), '/sessions/batch'));
Ksef::assertSentCount(9);
Ksef::assertNothingSent();
Ksef::recorded();                                                              // kolekcja żądań do KSeF
```

## Niezawodność i diagnostyka

- **Ponawianie:** błędy połączenia i odpowiedzi 5xx żądań tylko do odczytu są ponawiane z wykładniczym opóźnieniem
  (`KSEF_RETRY_ATTEMPTS=3`, `KSEF_RETRY_SLEEP=200` ms, `1` wyłącza ponawianie): odpytywanie statusów i UPO,
  pobieranie faktur, wyszukiwanie metadanych i uprawnień, challenge, klucze publiczne, status uwierzytelnienia
  i odświeżanie tokena. Otwierania i zamykania sesji, wysyłki faktur, przesyłania części paczki, wymiany tokena
  (redeem) oraz nadawania i odbierania uprawnień pakiet nigdy nie powtarza, bo powtórka mogłaby utworzyć drugą sesję
  lub fakturę. HTTP 429 również nie jest ponawiane: `ApiException::retryAfter()` podaje, ile KSeF każe czekać.
- **Logowanie:** ustaw `KSEF_LOG_CHANNEL` na kanał logów, aby zapisywać metodę, URL, status i czas każdego żądania.
  Treści, nagłówki, tokeny i faktury nigdy nie trafiają do logów, a podpisy w adresach przesyłania paczek są maskowane.
- **Kontrola połączenia:** `php artisan ksef:ping` uwierzytelnia się i odczytuje limity kontekstu
  (`GET /limits/context`).
- **About:** `php artisan about` pokazuje środowisko, metodę uwierzytelnienia, czy ustawiono dane dostępowe
  i certyfikat offline oraz kanał logów.

## Błędy

| Wyjątek | Kiedy |
|---|---|
| `InvalidInvoice` | faktura jest niekompletna albo niezgodna z XSD (`errors()` zwraca komunikaty libxml) |
| `AuthenticationException` | token jest błędny, unieważniony lub bez uprawnień |
| `ApiException` | KSeF odrzucił żądanie: `exceptionCode()`, `httpStatus()`, `isRateLimited()`, `retryAfter()` |
| `InvalidConfiguration` | brak NIP lub tokenu, nieznane środowisko |

KSeF stosuje limity żądań (HTTP 429 z `Retry-After`). W zadaniach kolejki zwolnij job na `retryAfter()` sekund.
Po HTTP 401 klient zapomina tokeny z cache i jednokrotnie powtarza żądanie z nowymi.

## Bezpieczeństwo

- Token KSeF jest odpowiednikiem hasła: trzymaj go w `.env` lub menedżerze sekretów, nigdy w repozytorium.
- Tokeny dostępowe i odświeżające trafiają do skonfigurowanego cache; użyj store'a niewspółdzielonego z niezaufanym kodem.
- Klucz symetryczny sesji istnieje tylko w pamięci, przez czas życia obiektu `OnlineSession`.

## Rozwój

```bash
composer install
composer ci   # pint --test, phpstan (poziom 8), pest
```

Testy walidują generowany XML oficjalnym schematem FA(3) i przechodzą cały przepływ uwierzytelniania oraz sesji na
zasymulowanym API, które odszyfrowuje dane testowym kluczem RSA.

## Autor

Pakiet tworzy i rozwija **Kamil Ćwiertnia**, [beziworld.eu](https://beziworld.eu), [biuro@beziworld.eu](mailto:biuro@beziworld.eu).
Potrzebujesz integracji z KSeF dla ERP, sklepu lub systemu fakturowego? Zapraszam do kontaktu przez [beziworld.eu](https://beziworld.eu).

## Licencja

MIT. Pliki XSD FA(3) w `resources/schema` publikuje Ministerstwo Finansów. Pakiet nie jest powiązany z Ministerstwem Finansów.
