<?php

declare(strict_types=1);

namespace Beziworld\Gls\Data;

use Beziworld\Gls\Support\Field;
use Beziworld\Gls\Support\Soap;

/**
 * GLS ParcelShop (pickup point or parcel locker).
 *
 * Built from the ParcelShop, ParcelShop3 and ServiceSDS structures. The
 * identifier is the value passed to Consignment::toParcelShop() for
 * ShopDelivery. Opening hours are keyed by ISO day of the week (1 Monday to
 * 7 Sunday) with "open" and "close" times as returned by GLS.
 */
final readonly class ParcelShop
{
    public const int TYPE_UNKNOWN = 0;

    public const int TYPE_SHOP = 1;

    public const int TYPE_LOCKER = 2;

    public const int TYPE_SHOP_IN_SHOP = 3;

    public const int TYPE_KEEPER = 4;

    private const array DAYS = ['mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6, 'sun' => 7];

    /**
     * @param array<int, array{open: string, close: string}> $openingHours
     * @param list<string> $services
     * @param list<string> $payments
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $country,
        public string $zipcode,
        public string $city,
        public string $street,
        public ?int $type = null,
        public ?string $phone = null,
        public ?string $email = null,
        public ?float $latitude = null,
        public ?float $longitude = null,
        public ?float $distance = null,
        public array $openingHours = [],
        public array $services = [],
        public array $payments = [],
    ) {}

    /**
     * @param array<array-key, mixed> $data ParcelShop, ParcelShop2, ParcelShop3 or ServiceSDS structure.
     */
    public static function fromArray(array $data): self
    {
        $names = array_filter([Field::string($data, 'name1'), Field::string($data, 'name2'), Field::string($data, 'name3')], static fn(?string $item): bool => $item !== null);

        return new self(
            id: Field::string($data, 'id') ?? '',
            name: implode(' ', $names),
            country: Field::string($data, 'country') ?? '',
            zipcode: Field::string($data, 'zipcode') ?? '',
            city: Field::string($data, 'city') ?? '',
            street: Field::string($data, 'street') ?? '',
            type: Field::int($data, 'type'),
            phone: Field::string($data, 'phone'),
            email: Field::string($data, 'email'),
            latitude: Field::float($data, 'gps_lati'),
            longitude: Field::float($data, 'gps_long'),
            distance: Field::float($data, 'distance'),
            openingHours: self::openingHours($data),
            services: array_values(array_filter(array_map(
                static fn(array $item): ?string => Field::string($item, 'srv'),
                Soap::items($data['services'] ?? null),
            ), static fn(?string $item): bool => $item !== null)),
            payments: array_values(array_filter(array_map(
                static fn(array $item): ?string => Field::string($item, 'type'),
                Soap::items($data['payments'] ?? null),
            ), static fn(?string $item): bool => $item !== null)),
        );
    }

    public function isLocker(): bool
    {
        return $this->type === self::TYPE_LOCKER;
    }

    /**
     * One-line address, for example "ul. Prosta 1, 00-001 Warszawa".
     */
    public function address(): string
    {
        return trim(sprintf('%s, %s %s', $this->street, $this->zipcode, $this->city), ' ,');
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<int, array{open: string, close: string}>
     */
    private static function openingHours(array $data): array
    {
        $hours = [];

        foreach (Soap::items($data['opening'] ?? null) as $item) {
            $day = Field::int($item, 'day');
            $open = Field::string($item, 'open');
            $close = Field::string($item, 'close');

            // ParcelShop2 and ParcelShop3 number the days from 0 (Monday) to 6 (Sunday).
            if ($day !== null && $open !== null && $close !== null) {
                $hours[$day + 1] = ['open' => $open, 'close' => $close];
            }
        }

        foreach (self::DAYS as $prefix => $day) {
            $open = Field::string($data, $prefix . '_open');
            $close = Field::string($data, $prefix . '_close');

            if (! isset($hours[$day]) && $open !== null && $close !== null) {
                $hours[$day] = ['open' => $open, 'close' => $close];
            }
        }

        ksort($hours);

        return $hours;
    }
}
