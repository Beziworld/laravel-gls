<?php

declare(strict_types=1);

use Beziworld\Gls\Data\Address;
use Beziworld\Gls\Data\Consignment;
use Beziworld\Gls\Data\Parcel;
use Beziworld\Gls\Data\Services;
use Beziworld\Gls\Exceptions\InvalidConsignment;

function receiver(?string $phone = '600700800', ?string $contact = 'anna@example.com'): Address
{
    return new Address('Anna Kowalska', '30-001', 'Kraków', 'Długa 5/3', 'pl', phone: $phone, contact: $contact);
}

it('builds the Consign structure with receiver, parcels, totals and services', function (): void {
    $data = Consignment::to(receiver())
        ->withParcel(2.5, 'BOX-1')
        ->withParcel(1.25)
        ->withReferences('ORDER-1')
        ->withCod(149.99)
        ->withDeliveryBy12()
        ->withDate('2026-11-05 14:00')
        ->toArray();

    expect($data)->toMatchArray([
        'rname1' => 'Anna Kowalska',
        'rcountry' => 'PL',
        'rzipcode' => '30-001',
        'rcity' => 'Kraków',
        'rstreet' => 'Długa 5/3',
        'rphone' => '600700800',
        'rcontact' => 'anna@example.com',
        'references' => 'ORDER-1',
        'quantity' => 2,
        'weight' => 3.75,
        'date' => '2026-11-05',
        'srv_bool' => ['cod' => true, 's12' => true, 'cod_amount' => 149.99],
        'parcels' => ['items' => [['reference' => 'BOX-1', 'weight' => 2.5], ['reference' => null, 'weight' => 1.25]]],
    ])->not->toHaveKeys(['rname2', 'notes', 'srv_sds', 'sendaddr', 'pfc']);
});

it('is immutable: every builder method returns a new instance', function (): void {
    $base = Consignment::to(receiver());
    $withParcel = $base->withParcel(1.0);

    expect($base->parcels)->toBe([])
        ->and($withParcel->parcels)->toHaveCount(1)
        ->and($withParcel)->not->toBe($base);
});

it('delivers to a ParcelShop with the SDS service', function (): void {
    $data = Consignment::to(receiver())->withParcel(1.0)->toParcelShop('PL12345-6789')->toArray();

    expect($data['srv_bool'])->toBe(['sds' => true])
        ->and($data['srv_sds'])->toBe(['id' => 'PL12345-6789']);
});

it('adds the sender address, delivery at work and Saturday delivery', function (): void {
    $data = Consignment::to(receiver())
        ->withParcel(1.0)
        ->from(new Address('ACME Sp. z o.o.', '00-001', 'Warszawa', 'Prosta 1'))
        ->withDeliveryAtWork('Jan Nowak', floor: '3')
        ->withSaturdayDelivery()
        ->withPfc('MPK1')
        ->withNotes(str_repeat('x', 100))
        ->toArray();

    expect($data['sendaddr'])->toBe(['name1' => 'ACME Sp. z o.o.', 'name2' => '', 'name3' => '', 'country' => 'PL', 'zipcode' => '00-001', 'city' => 'Warszawa', 'street' => 'Prosta 1'])
        ->and($data['srv_daw'])->toBe(['name' => 'Jan Nowak', 'floor' => '3'])
        ->and($data['srv_bool'])->toBe(['daw' => true, 'sat' => true])
        ->and($data['pfc'])->toBe('MPK1')
        ->and(mb_strlen($data['notes']))->toBe(80);
});

it('rejects consignments ADE would refuse', function (Consignment $consignment, string $message): void {
    expect(fn(): array => $consignment->toArray())->toThrow(InvalidConsignment::class, $message);
})->with([
    'no parcels' => [fn(): Consignment => Consignment::to(receiver()), 'at least one parcel'],
    'too light' => [fn(): Consignment => Consignment::to(receiver())->withParcel(0.001), '0.01 kg'],
    'long references' => [fn(): Consignment => Consignment::to(receiver())->withParcel(1.0)->withReferences(str_repeat('R', 26)), '25 characters'],
    'long parcel reference' => [fn(): Consignment => Consignment::to(receiver())->withParcel(1.0, str_repeat('R', 26)), '25 characters'],
    'zero COD' => [fn(): Consignment => Consignment::to(receiver())->withParcel(1.0)->withCod(0.0), 'COD amount'],
    'SDS without contact' => [fn(): Consignment => Consignment::to(receiver(null, null))->withParcel(1.0)->toParcelShop('PL1'), 'phone or e-mail'],
    'SDS without point' => [fn(): Consignment => Consignment::to(receiver())->withParcel(1.0)->withServices(new Services(shopDelivery: true)), 'ParcelShop identifier'],
]);

it('reads a consignment returned by ADE, with parcel numbers and the ParcelShop', function (): void {
    $consignment = Consignment::fromArray([
        'rname1' => 'Anna Kowalska', 'rcountry' => 'PL', 'rzipcode' => '30-001', 'rcity' => 'Kraków', 'rstreet' => 'Długa 5',
        'rphone' => '', 'references' => 'ORDER-1', 'quantity' => '2', 'weight' => '3.5', 'date' => '2026-11-05',
        'srv_ade' => 'COD 149.99PLN,SDS', 'srv_bool' => ['cod' => 'true', 'cod_amount' => '149.99', 'sds' => 'true', 'sat' => 'false'],
        'srv_sds' => ['id' => 'PL1', 'name1' => 'Kiosk', 'city' => 'Kraków'],
        'parcels' => ['items' => [['number' => '12345678901', 'weight' => '2.5'], ['number' => '', 'weight' => '1']]],
    ], 77);

    expect($consignment->id)->toBe(77)
        ->and($consignment->receiver->phone)->toBeNull()
        ->and($consignment->quantity)->toBe(2)
        ->and($consignment->weight)->toBe(3.5)
        ->and($consignment->services->cod)->toBeTrue()
        ->and($consignment->services->codAmount)->toBe(149.99)
        ->and($consignment->services->saturday)->toBeFalse()
        ->and($consignment->services->ade)->toBe('COD 149.99PLN,SDS')
        ->and($consignment->parcelShopId)->toBe('PL1')
        ->and($consignment->parcelShop?->name)->toBe('Kiosk')
        ->and($consignment->parcelNumbers())->toBe(['12345678901'])
        ->and($consignment->parcels[1])->toEqual(new Parcel(1.0));
});
