<?php

declare(strict_types=1);

use Beziworld\Gls\Data\Address;
use Beziworld\Gls\Data\Consignment;
use Beziworld\Gls\Exceptions\ApiException;
use Beziworld\Gls\Exceptions\InvalidConsignment;
use Beziworld\Gls\Facades\Gls;
use Beziworld\Gls\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('adds a consignment to the preparing box', function (): void {
    fakeAde(['adePreparingBox_Insert' => TestCase::returning('adePreparingBox_Insert', '<id>1234</id>')]);

    $id = Gls::createConsignment(
        Consignment::to(new Address('Anna Kowalska', '30-001', 'Kraków', 'Długa 5', phone: '600700800'))
            ->withParcel(2.5, 'BOX-1')
            ->withParcel(1.0, 'BOX-2')
            ->withReferences('ORDER-1')
            ->withCod(149.99)
            ->toParcelShop('PL12345'),
    );

    expect($id)->toBe(1234);

    $insert = sentFor('adePreparingBox_Insert')[0];
    $consign = 'ns1:consign_prep_data/';

    expect(sentText($insert, 'ns1:session'))->toBe('SESSION-1')
        ->and(sentText($insert, $consign . 'ns1:rname1'))->toBe('Anna Kowalska')
        ->and(sentText($insert, $consign . 'ns1:rcountry'))->toBe('PL')
        ->and(sentText($insert, $consign . 'ns1:references'))->toBe('ORDER-1')
        ->and(sentText($insert, $consign . 'ns1:quantity'))->toBe('2')
        ->and(sentText($insert, $consign . 'ns1:weight'))->toBe('3.5')
        ->and(sentText($insert, $consign . 'ns1:srv_bool/ns1:cod'))->toBe('true')
        ->and(sentText($insert, $consign . 'ns1:srv_bool/ns1:cod_amount'))->toBe('149.99')
        ->and(sentText($insert, $consign . 'ns1:srv_bool/ns1:sds'))->toBe('true')
        ->and(sentText($insert, $consign . 'ns1:srv_sds/ns1:id'))->toBe('PL12345')
        ->and(sentCount($insert, $consign . 'ns1:parcels/ns1:items'))->toBe(2)
        ->and(sentText($insert, $consign . 'ns1:parcels/ns1:items[2]/ns1:reference'))->toBe('BOX-2');
});

it('validates the consignment before logging in', function (): void {
    fakeAde();

    expect(fn(): int => Gls::createConsignment(Consignment::to(new Address('A', '00-001', 'Warszawa', 'Prosta 1'))))
        ->toThrow(InvalidConsignment::class);

    Http::assertNothingSent();
});

it('exposes the ADE error code, fault string and detail', function (): void {
    fakeAde(['adePreparingBox_Insert' => TestCase::fault('err_cons_weight_of_parcel_is_to_large', 'weight: 45', 'adePreparingBox_Insert', '31.5')]);

    try {
        Gls::createConsignment(Consignment::to(new Address('A', '00-001', 'Warszawa', 'Prosta 1'))->withParcel(45.0));
        $this->fail('The fault was not reported.');
    } catch (ApiException $exception) {
        expect($exception->errorCode())->toBe('err_cons_weight_of_parcel_is_to_large')
            ->and($exception->faultString())->toBe('weight: 45')
            ->and($exception->detail())->toBe('31.5')
            ->and($exception->operation())->toBe('adePreparingBox_Insert')
            ->and($exception->getMessage())->toBe('GLS adePreparingBox_Insert failed: err_cons_weight_of_parcel_is_to_large (weight: 45)')
            ->and($exception->isNotFound())->toBeFalse();
    }

    expect(sentFor('adePreparingBox_Insert'))->toHaveCount(1);
});

it('reports an HTML error page as an HTTP error', function (): void {
    fakeAde(['adeServices_GetMaxCOD' => Http::response('<!DOCTYPE html><title>503 | Service Unavailable</title>', 503)]);

    try {
        Gls::maxCod();
        $this->fail('The HTTP error was not reported.');
    } catch (ApiException $exception) {
        expect($exception->httpStatus())->toBe(503)
            ->and($exception->errorCode())->toBeNull()
            ->and($exception->getMessage())->toContain('HTTP status 503');
    }
});

it('reads a consignment from the preparing box', function (): void {
    fakeAde(['adePreparingBox_GetConsign' => TestCase::returning(
        'adePreparingBox_GetConsign',
        '<rname1>Anna</rname1><rcountry>PL</rcountry><rzipcode>30-001</rzipcode><rcity>Kraków</rcity><rstreet>Długa 5</rstreet>'
        . '<quantity>1</quantity><weight>2.5</weight><srv_ade>COD 10.00PLN</srv_ade><srv_bool><cod>true</cod><cod_amount>10</cod_amount></srv_bool>'
        . '<parcels><items><number></number><reference>R1</reference><weight>2.5</weight></items></parcels>',
    )]);

    $consignment = Gls::consignment(1234);

    expect($consignment->id)->toBe(1234)
        ->and($consignment->receiver->city)->toBe('Kraków')
        ->and($consignment->services->codAmount)->toBe(10.0)
        ->and($consignment->parcels)->toHaveCount(1)
        ->and($consignment->parcels[0]->number)->toBeNull()
        ->and(sentText(sentFor('adePreparingBox_GetConsign')[0], 'ns1:id'))->toBe('1234');
});

it('walks every page of preparing box identifiers', function (): void {
    $full = implode('', array_map(static fn(int $id): string => '<items>' . $id . '</items>', range(300, 201)));
    fakeAde(['adePreparingBox_GetConsignIDs' => [
        TestCase::returning('adePreparingBox_GetConsignIDs', $full),
        TestCase::returning('adePreparingBox_GetConsignIDs', '<items>200</items><items>199</items>'),
    ]]);

    $ids = Gls::consignmentIds();
    $calls = sentFor('adePreparingBox_GetConsignIDs');

    expect($ids)->toHaveCount(102)
        ->and($ids[0])->toBe(300)
        ->and($ids[101])->toBe(199)
        ->and($calls)->toHaveCount(2)
        ->and(sentText($calls[0], 'ns1:id_start'))->toBe('0')
        ->and(sentText($calls[1], 'ns1:id_start'))->toBe('201');
});

it('deletes consignments by identifier and by parcel number', function (): void {
    fakeAde([
        'adePreparingBox_DeleteConsign' => TestCase::returning('adePreparingBox_DeleteConsign', '<id>1234</id>'),
        'adePreparingBox_DeleteParcel' => TestCase::returning('adePreparingBox_DeleteParcel', '<id>1235</id>'),
    ]);

    expect(Gls::deleteConsignment(1234))->toBe(1234)
        ->and(Gls::deleteConsignmentByParcel('12345678901'))->toBe(1235)
        ->and(sentText(sentFor('adePreparingBox_DeleteParcel')[0], 'ns1:number'))->toBe('12345678901');
});

it('downloads labels in the configured mode', function (): void {
    fakeAde(['adePreparingBox_GetConsignLabels' => TestCase::returning('adePreparingBox_GetConsignLabels', '<labels>' . base64_encode('%PDF-1.4 label') . '</labels>')]);

    $label = Gls::labels(1234);

    expect($label->content)->toBe('%PDF-1.4 label')
        ->and($label->format)->toBe('roll_160x100_pdf')
        ->and($label->mimeType())->toBe('application/pdf')
        ->and(sentText(sentFor('adePreparingBox_GetConsignLabels')[0], 'ns1:mode'))->toBe('roll_160x100_pdf');
});

it('downloads one ZPL label per parcel', function (): void {
    fakeAde(['adePreparingBox_GetConsignLabelsExt' => TestCase::returning(
        'adePreparingBox_GetConsignLabelsExt',
        '<items><number>11111111111</number><file>' . base64_encode('^XA1^XZ') . '</file></items>'
        . '<items><number>22222222222</number><file>' . base64_encode('^XA2^XZ') . '</file></items>',
    )]);

    $labels = Gls::parcelLabels(1234, 'roll_160x100_zebra');

    expect($labels)->toHaveCount(2)
        ->and($labels[1]->number)->toBe('22222222222')
        ->and($labels[1]->content)->toBe('^XA2^XZ')
        ->and($labels[0]->mimeType())->toBe('application/x-zpl');
});

it('downloads labels of several consignments in one file', function (): void {
    fakeAde(['adePreparingBox_GetConsignsLabels' => TestCase::returning('adePreparingBox_GetConsignsLabels', '<labels>' . base64_encode('%PDF') . '</labels>')]);

    Gls::consignmentsLabels([1, 2], 'four_labels_on_a4_pdf');

    $call = sentFor('adePreparingBox_GetConsignsLabels')[0];

    expect(sentCount($call, 'ns1:consigns_ids/ns1:items'))->toBe(2)
        ->and(sentText($call, 'ns1:mode'))->toBe('four_labels_on_a4_pdf');
});

it('creates a pickup confirmation and maps the new consignment identifiers', function (): void {
    fakeAde([
        'adePickup_Create' => TestCase::returning('adePickup_Create', '<id>77</id>'),
        'adePickup_GetConsignBinds' => TestCase::returning('adePickup_GetConsignBinds', '<items><id>9001</id><id_src>1234</id_src></items><items><id>9002</id><id_src>1235</id_src></items>'),
    ]);

    expect(Gls::createPickup([1234, 1235], str_repeat('Evening pickup ', 5)))->toBe(77)
        ->and(Gls::pickupConsignmentMap(77))->toBe([1234 => 9001, 1235 => 9002]);

    $create = sentFor('adePickup_Create')[0];

    expect(sentCount($create, 'ns1:consigns_ids/ns1:items'))->toBe(2)
        ->and(mb_strlen(sentText($create, 'ns1:desc')))->toBe(40);
});

it('gives the pickup confirmation a default description', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-11-04 15:30:00', new DateTimeZone('Europe/Warsaw')));
    fakeAde(['adePickup_Create' => TestCase::returning('adePickup_Create', '<id>78</id>')]);

    Gls::createPickup([1]);

    expect(sentText(sentFor('adePickup_Create')[0], 'ns1:desc'))->toBe('Pickup 2026-11-04 15:30');
});

it('reads pickup confirmations and their consignments', function (): void {
    fakeAde([
        'adePickup_Get' => TestCase::returning('adePickup_Get', '<desc>Evening</desc><quantity>3</quantity><weight>7.5</weight><datetime>2026-11-04 14:25:02</datetime>'),
        'adePickup_GetIDs' => TestCase::returning('adePickup_GetIDs', '<items>78</items><items>77</items>'),
        'adePickup_GetConsignIDs' => TestCase::returning('adePickup_GetConsignIDs', '<items>9002</items>'),
        'adePickup_GetConsign' => TestCase::returning('adePickup_GetConsign', '<rname1>Anna</rname1><parcels><items><number>12345678901</number><weight>1</weight></items></parcels>'),
    ]);

    $pickup = Gls::pickup(77);

    expect($pickup->description)->toBe('Evening')
        ->and($pickup->weight)->toBe(7.5)
        ->and(Gls::pickupIds())->toBe([78, 77])
        ->and(Gls::pickupConsignmentIds(77))->toBe([9002])
        ->and(Gls::pickupConsignment(9002)->parcelNumbers())->toBe(['12345678901'])
        ->and(sentText(sentFor('adePickup_GetConsignIDs')[0], 'ns1:id'))->toBe('77');
});

it('downloads the pickup receipt and labels', function (): void {
    fakeAde([
        'adePickup_GetReceipt' => TestCase::returning('adePickup_GetReceipt', '<receipt>' . base64_encode('%PDF receipt') . '</receipt>'),
        'adePickup_GetLabels' => TestCase::returning('adePickup_GetLabels', '<labels>' . base64_encode('%PDF all') . '</labels>'),
        'adePickup_GetConsignLabels' => TestCase::returning('adePickup_GetConsignLabels', '<labels>' . base64_encode('%PDF one') . '</labels>'),
        'adePickup_GetParcelsLabels' => TestCase::returning('adePickup_GetParcelsLabels', '<labels>' . base64_encode('%PDF parcels') . '</labels>'),
    ]);

    expect(Gls::pickupReceipt(77)->content)->toBe('%PDF receipt')
        ->and(Gls::pickupLabels(77)->content)->toBe('%PDF all')
        ->and(Gls::pickupConsignmentLabels(9002)->content)->toBe('%PDF one')
        ->and(Gls::parcelsLabels(['11111111111', '22222222222'])->content)->toBe('%PDF parcels')
        ->and(sentText(sentFor('adePickup_GetReceipt')[0], 'ns1:mode'))->toBe('condensed')
        ->and(sentCount(sentFor('adePickup_GetParcelsLabels')[0], 'ns1:numbers/ns1:items'))->toBe(2);
});

it('fails when a document is missing from the response', function (): void {
    fakeAde(['adePickup_GetReceipt' => TestCase::returning('adePickup_GetReceipt', '')]);

    Gls::pickupReceipt(77);
})->throws(ApiException::class, 'return.receipt is missing');

it('finds a consignment by parcel number', function (): void {
    fakeAde(['adePickup_ParcelNumberSearch' => TestCase::returning('adePickup_ParcelNumberSearch', '<rname1>Anna</rname1><references>ORDER-1</references>')]);

    expect(Gls::findParcel('12345678901')->references)->toBe('ORDER-1');
});

it('orders a courier for a pickup date', function (): void {
    fakeAde(['adeCourier_Order' => TestCase::returning('adeCourier_Order', '<value>true</value>')]);

    expect(Gls::orderCourier(3, new DateTimeImmutable('2026-11-05'), true))->toBeTrue();

    $call = sentFor('adeCourier_Order')[0];

    expect(sentText($call, 'ns1:parcelamount'))->toBe('3')
        ->and(sentText($call, 'ns1:date'))->toBe('2026-11-05')
        ->and(sentText($call, 'ns1:emailnotification'))->toBe('true');
});

it('reads allowed and guaranteed services', function (): void {
    fakeAde([
        'adeServices_GetAllowed' => TestCase::returning('adeServices_GetAllowed', '<srv_ade>COD,EXW,ROD,SDS</srv_ade><srv_bool><cod>true</cod><exw>true</exw><rod>true</rod><sds>true</sds><sat>false</sat></srv_bool>'),
        'adeServices_GetGuaranteed' => TestCase::returning('adeServices_GetGuaranteed', '<srv_ade>12:00,SAT</srv_ade><srv_bool><s10>false</s10><s12>true</s12><sat>true</sat></srv_bool>'),
    ]);

    $allowed = Gls::allowedServices();
    $guaranteed = Gls::guaranteedServices(' 30-001 ');

    expect($allowed->enabled())->toBe(['cod', 'exw', 'rod', 'sds'])
        ->and($allowed->ade)->toBe('COD,EXW,ROD,SDS')
        ->and($guaranteed->deliveryBy10)->toBeFalse()
        ->and($guaranteed->deliveryBy12)->toBeTrue()
        ->and($guaranteed->saturday)->toBeTrue()
        ->and(sentText(sentFor('adeServices_GetGuaranteed')[0], 'ns1:zipcode'))->toBe('30-001');
});

it('reads account limits and ShopDelivery countries', function (): void {
    fakeAde([
        'adeServices_GetMaxParcelWeights' => TestCase::returning('adeServices_GetMaxParcelWeights', '<weight_max_national>31.5</weight_max_national><weight_max_international>40</weight_max_international>'),
        'adeServices_GetCountriesSDS' => TestCase::returning('adeServices_GetCountriesSDS', '<items>PL</items><items>DE</items>'),
    ]);

    $limits = Gls::maxParcelWeights();

    expect($limits->national)->toBe(31.5)
        ->and($limits->international)->toBe(40.0)
        ->and(Gls::shopDeliveryCountries())->toBe(['PL', 'DE']);
});

it('checks postal codes', function (): void {
    fakeAde([
        'adeZip_GetCity' => [TestCase::returning('adeZip_GetCity', '<city>Kraków</city>'), TestCase::fault('err_zipcode_not_found', '', 'adeZip_GetCity')],
        'adeZip_GetCities' => TestCase::returning('adeZip_GetCities', '<items>Kraków</items>'),
    ]);

    expect(Gls::city('30-001'))->toBe('Kraków')
        ->and(Gls::city('99-999'))->toBeNull()
        ->and(Gls::cities('30-001', 'pl'))->toBe(['Kraków'])
        ->and(sentText(sentFor('adeZip_GetCities')[0], 'ns1:country'))->toBe('PL');
});

it('searches ParcelShops near a postal code', function (): void {
    fakeAde(['adeParcelShop3_SearchByZip' => [
        TestCase::returning('adeParcelShop3_SearchByZip', '<items><id>PL1</id><type>1</type><name1>Kiosk</name1><zipcode>30-001</zipcode><city>Kraków</city></items>'
            . '<items><id>PL2</id><type>2</type><name1>Locker</name1></items>'),
        TestCase::fault('err_parcelshop_not_found_for_given_zipcode', '', 'adeParcelShop3_SearchByZip'),
    ]]);

    $shops = Gls::parcelShops('30-001', 'Długa');

    expect($shops)->toHaveCount(2)
        ->and($shops[0]->name)->toBe('Kiosk')
        ->and($shops[1]->isLocker())->toBeTrue()
        ->and(Gls::parcelShops('99-999'))->toBe([]);

    $search = sentFor('adeParcelShop3_SearchByZip');

    expect(sentText($search[0], 'ns1:street'))->toBe('Długa')
        ->and(sentCount($search[1], 'ns1:street'))->toBe(0);
});

it('finds a ParcelShop by identifier', function (): void {
    fakeAde(['adeParcelShop_SearchByID' => [
        TestCase::returning('adeParcelShop_SearchByID', '<id>PL1</id><name1>Kiosk</name1><mon_open>08:00</mon_open><mon_close>18:00</mon_close>'),
        TestCase::fault('err_parcelshop_not_found', '', 'adeParcelShop_SearchByID'),
    ]]);

    expect(Gls::parcelShop('PL1')?->openingHours)->toBe([1 => ['open' => '08:00', 'close' => '18:00']])
        ->and(Gls::parcelShop('PL404'))->toBeNull();
});

it('lists every ParcelShop of a country', function (): void {
    fakeAde(['adeParcelShop3_GetByCountry' => TestCase::returning('adeParcelShop3_GetByCountry', '<items><id>PL1</id></items>')]);

    expect(Gls::parcelShopsInCountry('pl'))->toHaveCount(1);

    Http::assertSent(fn(Request $request): bool => adeOperation($request) === 'adeParcelShop3_GetByCountry' && sentText($request, 'ns1:country') === 'PL');
});

it('returns tracking helpers for a parcel', function (): void {
    fakeAde([
        'adeTrackID_Get' => [TestCase::returning('adeTrackID_Get', '<track_id>ZX12AB</track_id>'), TestCase::fault('err_no_track_id', '', 'adeTrackID_Get')],
        'adePOD_Get' => TestCase::returning('adePOD_Get', '<file_pdf>' . base64_encode('%PDF pod') . '</file_pdf>'),
    ]);

    $pod = Gls::proofOfDelivery('12345678901');

    expect(Gls::trackId('12345678901'))->toBe('ZX12AB')
        ->and(Gls::trackId('12345678902'))->toBeNull()
        ->and($pod->content)->toBe('%PDF pod')
        ->and($pod->number)->toBe('12345678901')
        ->and(Gls::trackingUrl('12345678901'))->toBe('https://gls-group.com/PL/pl/sledzenie-paczek/?match=12345678901');
});

it('rethrows faults other than not found from lookup helpers', function (): void {
    fakeAde(['adeZip_GetCity' => TestCase::fault('err_user_insufficient_permissions', '', 'adeZip_GetCity')]);

    Gls::city('30-001');
})->throws(ApiException::class, 'err_user_insufficient_permissions');

it('calls any operation with the session', function (): void {
    fakeAde(['adeProfile_GetActive' => TestCase::returning('adeProfile_GetActive', '<id>1</id><desc>Main</desc>')]);

    expect(Gls::call('adeProfile_GetActive'))->toBe(['return' => ['id' => '1', 'desc' => 'Main']]);
});
