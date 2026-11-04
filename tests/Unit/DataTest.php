<?php

declare(strict_types=1);

use Beziworld\Gls\Data\Document;
use Beziworld\Gls\Data\ParcelShop;
use Beziworld\Gls\Data\Pickup;
use Beziworld\Gls\Data\Services;
use Beziworld\Gls\Exceptions\InvalidConfiguration;
use Beziworld\Gls\GlsConfig;
use Beziworld\Gls\Support\TrackingUrl;

it('sends only the enabled services and reads ServicesBool flags back', function (): void {
    $services = new Services(cod: true, codAmount: 99.999, deliveryBy10: true, shopReturn: true);

    expect($services->toArray())->toBe(['cod' => true, 's10' => true, 'srs' => true, 'cod_amount' => 100.0])
        ->and($services->enabled())->toBe(['cod', 's10', 'srs'])
        ->and($services->has('S10'))->toBeTrue()
        ->and($services->has('sat'))->toBeFalse()
        ->and((new Services())->isEmpty())->toBeTrue();

    $read = Services::fromArray(['s12' => 'true', 'sat' => '1', 'cod' => 'false', 'ps' => 'true'], '12:00,SAT');

    expect($read->deliveryBy12)->toBeTrue()
        ->and($read->saturday)->toBeTrue()
        ->and($read->pickAndShip)->toBeTrue()
        ->and($read->cod)->toBeFalse()
        ->and($read->ade)->toBe('12:00,SAT');
});

it('reads a ParcelShop3 point with numbered opening days', function (): void {
    $shop = ParcelShop::fromArray([
        'id' => 'PL12345', 'type' => '2', 'name1' => 'GLS Locker', 'name2' => 'Żabka', 'country' => 'PL', 'zipcode' => '00-001',
        'city' => 'Warszawa', 'street' => 'Prosta 1', 'gps_lati' => '52.23', 'gps_long' => '21.01',
        'opening' => ['items' => [['day' => '0', 'open' => '08:00', 'close' => '20:00'], ['day' => '6', 'open' => '10:00', 'close' => '14:00']]],
        'services' => ['items' => ['srv' => 'SDS']],
        'payments' => ['items' => [['type' => 'CASH'], ['type' => 'CARD']]],
    ]);

    expect($shop->id)->toBe('PL12345')
        ->and($shop->name)->toBe('GLS Locker Żabka')
        ->and($shop->isLocker())->toBeTrue()
        ->and($shop->latitude)->toBe(52.23)
        ->and($shop->openingHours)->toBe([1 => ['open' => '08:00', 'close' => '20:00'], 7 => ['open' => '10:00', 'close' => '14:00']])
        ->and($shop->services)->toBe(['SDS'])
        ->and($shop->payments)->toBe(['CASH', 'CARD'])
        ->and($shop->address())->toBe('Prosta 1, 00-001 Warszawa');
});

it('reads opening hours of the first ParcelShop structure version', function (): void {
    $shop = ParcelShop::fromArray(['id' => 'PL1', 'distance' => '1.2', 'mon_open' => '09:00', 'mon_close' => '17:00', 'sun_open' => '', 'sun_close' => '']);

    expect($shop->openingHours)->toBe([1 => ['open' => '09:00', 'close' => '17:00']])
        ->and($shop->distance)->toBe(1.2)
        ->and($shop->type)->toBeNull();
});

it('decodes documents and derives the MIME type from the mode', function (string $mode, string $mime, string $extension): void {
    $document = Document::fromBase64(base64_encode('%PDF'), $mode);

    expect($document->content)->toBe('%PDF')
        ->and($document->mimeType())->toBe($mime)
        ->and($document->extension())->toBe($extension);
})->with([
    ['roll_160x100_pdf', 'application/pdf', 'pdf'],
    ['four_labels_on_a4_pdf', 'application/pdf', 'pdf'],
    ['roll_160x100_zebra_300', 'application/x-zpl', 'zpl'],
    ['roll_160x100_datamax', 'application/x-dpl', 'dpl'],
    ['condensed', 'application/pdf', 'pdf'],
]);

it('returns an empty document for an invalid base64 payload', function (): void {
    expect(Document::fromBase64('***', 'roll_160x100_pdf')->isEmpty())->toBeTrue();
});

it('reads the pickup creation time in the Warsaw time zone', function (): void {
    $pickup = Pickup::fromArray(5, ['desc' => 'Evening', 'quantity' => '3', 'weight' => '7.5', 'datetime' => '2026-11-04 14:25:02']);

    expect($pickup->createdAt?->toIso8601String())->toBe('2026-11-04T14:25:02+01:00')
        ->and($pickup->quantity)->toBe(3);
});

it('selects the production, test or overridden endpoint', function (): void {
    expect(GlsConfig::fromArray(['username' => 'u', 'password' => 'p'])->endpoint())->toBe('https://adeplus.gls-poland.com/adeplus/pm1/ade_webapi2.php?wsdl')
        ->and(GlsConfig::fromArray(['username' => 'u', 'password' => 'p', 'sandbox' => 'true'])->endpoint())->toBe('https://ade-test.gls-poland.com/adeplus/pm1/ade_webapi2.php?wsdl');

    $proxied = GlsConfig::fromArray(['username' => 'u', 'password' => 'p', 'endpoint' => 'https://proxy.test/ade']);

    expect($proxied->endpoint())->toBe('https://proxy.test/ade')
        ->and($proxied->namespace())->toBe(GlsConfig::ENDPOINT_PRODUCTION);
});

it('requires a user name and password', function (): void {
    GlsConfig::fromArray(['username' => 'u']);
})->throws(InvalidConfiguration::class, 'GLS_PASSWORD');

it('links to the public tracking page', function (): void {
    expect(TrackingUrl::for(' 12345678901 '))->toBe('https://gls-group.com/PL/pl/sledzenie-paczek/?match=12345678901')
        ->and(TrackingUrl::for('12345678901', 'EN'))->toBe('https://gls-group.com/PL/en/parcel-tracking/?match=12345678901');
});
