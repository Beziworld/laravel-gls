# Laravel GLS

[![tests](https://github.com/beziworld/laravel-gls/actions/workflows/tests.yml/badge.svg)](https://github.com/beziworld/laravel-gls/actions/workflows/tests.yml)
[![Latest Version](https://img.shields.io/packagist/v/beziworld/laravel-gls.svg)](https://packagist.org/packages/beziworld/laravel-gls)
[![License](https://img.shields.io/packagist/l/beziworld/laravel-gls.svg)](LICENSE.md)

Klient [GLS Poland](https://gls-group.com/PL/pl/) ADE-Plus WebAPI 2 dla Laravela:

- przesyłki w przygotowalni budowane typowanym, niemutowalnym builderem: odbiorca, paczki z wagą i referencjami,
  pobranie (COD), doręczenie do ParcelShopu (ShopDelivery), dostawa do 10:00 / 12:00 / w sobotę i pozostałe usługi ADE
- etykiety (PDF z rolki, PDF A4 po jednej lub cztery na stronie, ZPL 203/300 dpi, DPL) dla przesyłki, paczki lub zbiorczo
- potwierdzenia nadania z wydrukiem potwierdzenia, zamawianie kuriera
- wyszukiwanie punktów ParcelShop (z typem punktu: sklep, automat), weryfikacja kodów pocztowych, dostępne
  i gwarantowane usługi
- śledzenie: publiczny link, TrackID, potwierdzenie doręczenia
- obsługa sesji: jedno logowanie na proces (lub wspólna sesja w cache), automatyczne ponowne logowanie po wygaśnięciu
  sesji, wylogowanie
- wiele kont GLS (nazwane połączenia i dane podawane w trakcie działania)
- SOAP bez `ext-soap`: żądania idą przez klienta HTTP Laravela, więc można je łatwo zamockować w testach

[English documentation](README.md)

Inne pakiety GLS na Packagist to cienka nakładka na `ext-soap` dla Laravela 7 (`kerogos/gls-polska`) oraz SDK
niezależne od frameworka z 2014 roku (`webit/gls-ade`). Ten pakiet dodaje typowane DTO, builder przesyłek,
automatyczne odnawianie sesji, wiele kont, mockowalny transport i wsparcie dla Laravela 12 i 13.

## Instalacja

```bash
composer require beziworld/laravel-gls
php artisan vendor:publish --tag=gls-config   # opcjonalnie
```

```dotenv
GLS_USERNAME=...              # użytkownik ADE-Plus z dostępem do WebAPI
GLS_PASSWORD=...
GLS_SANDBOX=false             # true = ade-test.gls-poland.com (osobne konta)
GLS_INTEGRATOR=               # opcjonalny klucz integratora (adeLoginIntegrator)
GLS_LABEL_MODE=roll_160x100_pdf
GLS_RECEIPT_MODE=condensed
GLS_SESSION_STORE=            # opcjonalny store cache współdzielony przez workery, np. redis
```

Dostęp do WebAPI dla użytkownika ADE-Plus włącza GLS Poland (zapytaj swojego opiekuna handlowego). Żądania produkcyjne
trafiają na `https://adeplus.gls-poland.com/adeplus/pm1/ade_webapi2.php`, testowe na
`https://ade-test.gls-poland.com/adeplus/pm1/ade_webapi2.php`.

## Obsługa przesyłek

ADE działa w trzech krokach: przesyłka trafia do **przygotowalni**, drukowane są etykiety (paczki dostają wtedy
11-cyfrowe numery), a **potwierdzenie nadania** przekazuje przesyłki kurierowi. Utworzenia potwierdzenia nadania nie
można cofnąć.

```php
use Beziworld\Gls\Data\Address;
use Beziworld\Gls\Data\Consignment;
use Beziworld\Gls\Facades\Gls;

$id = Gls::createConsignment(
    Consignment::to(new Address(
        name: 'Anna Kowalska',
        zipcode: '30-001',
        city: 'Kraków',
        street: 'Długa 5/3',
        phone: '600700800',
        contact: 'anna@example.com',
    ))
        ->withParcel(2.5, 'BOX-1')        // waga w kg, referencja drukowana na etykiecie
        ->withParcel(1.0, 'BOX-2')
        ->withReferences('ORDER-1')       // do 25 znaków
        ->withCod(149.99)                 // pobranie, PLN
        ->withDeliveryBy12(),
);

$label = Gls::labels($id);                // Document: content (binarnie), format, mimeType(), extension()
Storage::put("labels/{$id}.{$label->extension()}", $label->content);

$consignment = Gls::consignment($id);     // paczki mają już numery
$consignment->parcelNumbers();            // ['12345678901', '12345678902']
```

Metody buildera: `withParcel()`, `withParcels()`, `withReferences()`, `withNotes()`, `withDate()`, `withPfc()` (MPK),
`from()` (adres nadawcy dozwolony dla konta), `withCod()`, `toParcelShop()`, `withDeliveryBy10()`, `withDeliveryBy12()`,
`withSaturdayDelivery()`, `receiverPays()` (EXW), `withDocumentReturn()` (ROD), `withShopReturn()` (SRS),
`withDeliveryAtWork()` (DAW) oraz `withServices(new Services(...))` dla pozostałych flag. Oczywiste błędy (brak paczki,
waga poniżej 0,01 kg, referencje dłuższe niż 25 znaków, pobranie bez kwoty, ShopDelivery bez punktu albo bez telefonu
lub e-maila odbiorcy) rzucają `InvalidConsignment` przed wysłaniem żądania.

ADE WebAPI nie ma pola wartości deklarowanej (ubezpieczenia); ubezpieczenie wynika z umowy z GLS.

Pozostałe operacje na przygotowalni: `consignmentIds()` (wszystkie strony), `deleteConsignment($id)`,
`deleteConsignmentByParcel($numer)`. Usunięcie przesyłki z nadanymi numerami paczek zużywa te numery z puli konta.

## Etykiety

```php
Gls::labels($id);                                   // jeden plik, tryb z konfiguracji
Gls::labels($id, 'four_labels_on_a4_pdf');
Gls::parcelLabels($id, 'roll_160x100_zebra');       // list<Document>, po jednej na paczkę, z ->number
Gls::consignmentsLabels([$id1, $id2]);              // kilka przesyłek w jednym pliku
```

Tryby: `roll_160x100_pdf`, `roll_160x100_vertical_pdf`, `roll_160x100_zebra` (ZPL), `roll_160x100_zebra_300` (ZPL
300 dpi), `roll_160x100_datamax` (DPL), `one_label_on_a4_pdf`, `one_label_on_a4_lt_pdf`, `one_label_on_a4_rt_pdf`,
`one_label_on_a4_lb_pdf`, `one_label_on_a4_rb_pdf`, `four_labels_on_a4_pdf`, `four_labels_on_a4_right_pdf`. GLS pozwala
drukować etykiety ponownie przez 60 dni.

## Potwierdzenia nadania

```php
$pickupId = Gls::createPickup([$id1, $id2], 'Odbiór wieczorny');   // opis do 40 znaków

$receipt = Gls::pickupReceipt($pickupId);           // with_barcodes | condensed | condensed_description_of_pickup
Gls::pickupLabels($pickupId);                       // etykiety wszystkich przesyłek z potwierdzenia
Gls::pickup($pickupId);                             // Pickup: description, quantity, weight, createdAt

$map = Gls::pickupConsignmentMap($pickupId);        // [id w przygotowalni => id na potwierdzeniu]
Gls::pickupConsignment($map[$id1]);                 // Consignment z numerami paczek
Gls::pickupConsignmentLabels($map[$id1]);
Gls::parcelsLabels(['12345678901']);                // etykiety po numerach paczek, z dowolnych potwierdzeń
Gls::findParcel('12345678901');                     // przesyłka zawierająca paczkę
Gls::pickupIds();
Gls::pickupConsignmentIds($pickupId);

Gls::orderCourier(parcels: 3, date: '2026-11-05');  // tylko bez stałych odbiorów, jedno zlecenie na dzień
```

Przesyłki dostają na potwierdzeniu nadania nowe identyfikatory; `pickupConsignmentMap()` je tłumaczy.

## Punkty ParcelShop

```php
$points = Gls::parcelShops('30-001', street: 'Długa');   // do 15 punktów w promieniu 50 km
$points[0]->id;              // przekaż do Consignment::toParcelShop()
$points[0]->type;            // ParcelShop::TYPE_SHOP, TYPE_LOCKER, TYPE_SHOP_IN_SHOP, TYPE_KEEPER
$points[0]->isLocker();
$points[0]->openingHours;    // [1 => ['open' => '08:00', 'close' => '20:00'], ...] (1 = poniedziałek)
$points[0]->latitude;

Gls::parcelShop('PL12345');           // ?ParcelShop
Gls::parcelShopsInCountry('PL');      // wszystkie punkty (duża odpowiedź, warto cache'ować)
Gls::shopDeliveryCountries();         // ['PL', 'DE', ...]
```

Wyszukiwanie punktów obsługuje AT, BE, DE, DK i PL. ShopDelivery wymaga telefonu lub e-maila odbiorcy.

## Usługi i kody pocztowe

```php
Gls::allowedServices()->enabled();              // ['cod', 'exw', 'rod', 'sds', ...]
Gls::guaranteedServices('30-001')->saturday;    // dostępność 10:00, 12:00 i soboty
Gls::maxCod();                                  // float, PLN
Gls::maxParcelWeights()->national;              // kg
Gls::city('30-001');                            // 'Kraków' albo null
Gls::cities('30-001');
```

## Śledzenie

```php
Gls::trackingUrl('12345678901');          // https://gls-group.com/PL/pl/sledzenie-paczek/?match=12345678901
Gls::trackingUrl('12345678901', 'en');
Gls::trackId('12345678901');              // TrackID albo null
Gls::proofOfDelivery('12345678901');      // Document (PDF)
```

ADE WebAPI nie zwraca zdarzeń śledzenia; użyj publicznej strony śledzenia albo API GLS Track and Trace.

## Sesje

Klient loguje się przy pierwszym wywołaniu i trzyma identyfikator sesji przez cały czas życia procesu. ADE utrzymuje
sesję przez 30 minut od ostatniego wywołania i pozwala na 10 sesji na użytkownika (najstarsza jest usuwana). Gdy ADE
odpowie `err_sess_expired` albo `err_sess_not_found`, klient loguje się ponownie i powtarza wywołanie jeden raz; taki
błąd oznacza, że operacja nie została wykonana. Ustaw `GLS_SESSION_STORE`, aby workery kolejki współdzieliły jedną sesję.
`Gls::logout()` kończy sesję, `Gls::logoutAll()` kończy sesje wszystkich użytych połączeń.

## Wiele kont

```php
// config/gls.php
'connections' => [
    'default' => ['username' => env('GLS_USERNAME'), 'password' => env('GLS_PASSWORD')],
    'magazyn-2' => ['username' => env('GLS_M2_USERNAME'), 'password' => env('GLS_M2_PASSWORD')],
],

Gls::connection('magazyn-2')->createConsignment($consignment);
Gls::using(['username' => $tenant->gls_user, 'password' => $tenant->gls_password])->labels($id);
```

Opcje poza `connections` (sandbox, timeout, tryby wydruku, store sesji) są wspólne i można je nadpisać w połączeniu.

## Błędy

Każdy wyjątek dziedziczy po `Beziworld\Gls\Exceptions\GlsException`, którego `errorCode()` zwraca kod błędu ADE.

| Wyjątek | Kiedy |
| --- | --- |
| `ApiException` | SOAP fault (`errorCode()` np. `err_cons_receiver_zipcode_is_invalid`, `faultString()` z odrzuconymi wartościami, `detail()`, `operation()`, `httpStatus()`), nieoczekiwany status HTTP |
| `AuthenticationException` | odrzucone logowanie: błędne dane, zablokowane konto, brak dostępu do WebAPI (dziedziczy po `ApiException`) |
| `ConnectionException` | brak połączenia z ADE; wywołanie nigdy nie jest powtarzane |
| `InvalidConsignment` | dane przesyłki odrzucone lokalnie, przed wysłaniem żądania |
| `InvalidConfiguration` | brak danych logowania albo nieznane połączenie |

```php
try {
    Gls::createConsignment($consignment);
} catch (ApiException $e) {
    $e->errorCode();   // 'err_cons_srv_sds_parcelshop_id_not_found'
    $e->isNotFound();
}
```

Wyszukiwania zwracają `null` lub `[]` zamiast wyjątku dla nieznanych kodów pocztowych, punktów ParcelShop i TrackID.
Każda inna operacja jest dostępna przez `Gls::call('adeProfile_GetIDs')`.

## Testy w aplikacji

`Gls::fake()` odpowiada na każdą operację ADE przygotowaną kopertą SOAP dobraną według nagłówka SOAPAction, na
endpointach sandbox i produkcji oraz na każdym endpoincie skonfigurowanym dla połączenia, więc w testach działają
prawdziwi klienci, obsługa sesji i obiekty danych, bez połączenia z siecią. Operacja bez przygotowanej odpowiedzi
dostaje błąd SOAP. Asercje widzą tylko zapytania wysłane do ADE.

```php
use Beziworld\Gls\Facades\Gls;

Gls::fake();   // przesyłka 1234, paczka 12345678901, potwierdzenie nadania 77, etykiety PDF
Gls::fake(['adeTrackID_Get' => '<track_id>AB12CD</track_id>']);   // zawartość elementu "return"

Gls::assertShipmentCreated(fn (string $soapBody) => str_contains($soapBody, 'Kowalski'));
Gls::assertLabelRequested(1234);
Gls::assertPickupOrdered();
Gls::assertNothingSent();
```

## Niezawodność i diagnostyka

- **Ponawianie:** błędy połączenia, HTTP 429 i 5xx bez błędu SOAP są ponawiane z rosnącym opóźnieniem
  (`GLS_RETRY_ATTEMPTS=3`, `GLS_RETRY_SLEEP=200` ms, `1` wyłącza; `retry` można nadpisać w połączeniu) dla logowania,
  odczytów, etykiet, potwierdzeń, dowodów doręczenia i słowników. Błędy SOAP są odpowiedzią usługi i nie są ponawiane
  (wygasła sesja nadal jest odnawiana raz). `adePreparingBox_Insert`, `adePreparingBox_DeleteConsign`,
  `adePreparingBox_DeleteParcel`, `adePickup_Create` i `adeCourier_Order` nigdy nie są ponawiane.
- **Logi:** `GLS_LOG_CHANNEL` wskazuje kanał logów, do którego trafia metoda, URL, status i czas każdego zapytania
  każdego połączenia. Treść SOAP, sesje i dane dostępowe nigdy nie są logowane.
- **Sprawdzenie połączenia:** `php artisan gls:ping [--connection=second-account]` loguje się i odczytuje usługi
  dostępne dla konta.
- **About:** `php artisan about` pokazuje domyślne połączenie, liczbę połączeń, środowisko, obecność danych
  dostępowych domyślnego połączenia, magazyn sesji i kanał logów.

ADE WebAPI nie zwraca zdarzeń śledzenia (tylko TrackID i dowód doręczenia), więc pakiet nie ma komendy odpytującej
statusy.

## Rozwój

```bash
composer install
composer ci   # pint --test, phpstan (poziom 8), pest
```

## Autor

Pakiet stworzył i rozwija **Kamil Ćwiertnia**, [beziworld.eu](https://beziworld.eu).

- E-mail: [biuro@beziworld.eu](mailto:biuro@beziworld.eu)
- Zgłoszenia: [GitHub issues](https://github.com/beziworld/laravel-gls/issues)

Potrzebujesz integracji wysyłek w swoim sklepie? Skontaktuj się przez [beziworld.eu](https://beziworld.eu).

### Inne pakiety autora

[laravel-inpost](https://github.com/beziworld/laravel-inpost) ·
[laravel-dpd](https://github.com/beziworld/laravel-dpd) ·
[laravel-dhl-parcel](https://github.com/beziworld/laravel-dhl-parcel) ·
[laravel-orlen-paczka](https://github.com/beziworld/laravel-orlen-paczka) ·
[laravel-furgonetka](https://github.com/beziworld/laravel-furgonetka) ·
[laravel-apaczka](https://github.com/beziworld/laravel-apaczka)

## Licencja

MIT. Zobacz [LICENSE.md](LICENSE.md). Pakiet nie jest powiązany z GLS.
