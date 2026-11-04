<?php

declare(strict_types=1);

namespace Beziworld\Gls\Data;

use Beziworld\Gls\Exceptions\InvalidConsignment;
use Beziworld\Gls\Support\Field;
use Beziworld\Gls\Support\Soap;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Consignment ("przesyłka"): one or more parcels for a single receiver.
 *
 * Built fluently and immutably: every with* method returns a new instance.
 *
 *     Consignment::to($receiver)
 *         ->withParcel(2.5, 'ORDER-1')
 *         ->withCod(149.99)
 *         ->toParcelShop('PL12345');
 *
 * The same class represents consignments read back from the preparing box
 * or from a pickup confirmation; then $id, $quantity, $weight and
 * $parcelShop are filled in and parcels carry their numbers.
 */
final readonly class Consignment
{
    public const int REFERENCES_LIMIT = 25;

    public const int NOTES_LIMIT = 80;

    /**
     * @param list<Parcel> $parcels
     * @param array<string, string>|null $deliveryAtWork ServiceDAW structure.
     */
    public function __construct(
        public Address $receiver,
        public array $parcels = [],
        public Services $services = new Services(),
        public ?string $references = null,
        public ?string $notes = null,
        public ?string $date = null,
        public ?string $pfc = null,
        public ?Address $sender = null,
        public ?string $parcelShopId = null,
        public ?array $deliveryAtWork = null,
        public ?int $id = null,
        public ?int $quantity = null,
        public ?float $weight = null,
        public ?ParcelShop $parcelShop = null,
    ) {}

    public static function to(Address $receiver): self
    {
        return new self($receiver);
    }

    /**
     * Adds a parcel; the weight is in kilograms, the reference is printed on its label.
     */
    public function withParcel(float $weight, ?string $reference = null): self
    {
        return $this->with(['parcels' => [...$this->parcels, new Parcel($weight, $reference)]]);
    }

    /**
     * @param list<Parcel> $parcels
     */
    public function withParcels(array $parcels): self
    {
        return $this->with(['parcels' => $parcels]);
    }

    /**
     * Consignment references printed on the labels (order number, short content description), up to 25 characters.
     */
    public function withReferences(string $references): self
    {
        return $this->with(['references' => $references]);
    }

    /**
     * Notes for GLS, truncated to 80 characters.
     */
    public function withNotes(string $notes): self
    {
        return $this->with(['notes' => mb_substr($notes, 0, self::NOTES_LIMIT)]);
    }

    /**
     * Shipping date (a working day); GLS uses the nearest working day when it is not given.
     */
    public function withDate(DateTimeInterface|string $date): self
    {
        return $this->with(['date' => CarbonImmutable::parse($date)->format('Y-m-d')]);
    }

    /**
     * Cost centre ("MPK") identifier, when the account uses cost centres.
     */
    public function withPfc(string $pfc): self
    {
        return $this->with(['pfc' => $pfc]);
    }

    /**
     * Sender address printed on the label; it must be one of the addresses allowed for the account.
     */
    public function from(Address $sender): self
    {
        return $this->with(['sender' => $sender]);
    }

    public function withServices(Services $services): self
    {
        return $this->with(['services' => $services]);
    }

    /**
     * Cash on delivery (COD) for the given amount in PLN.
     */
    public function withCod(float $amount): self
    {
        return $this->with(['services' => $this->services->with(['cod' => true, 'codAmount' => $amount])]);
    }

    /**
     * Delivery to a ParcelShop (ShopDelivery, SDS); the receiver needs a phone or an e-mail.
     */
    public function toParcelShop(string $parcelShopId): self
    {
        return $this->with([
            'parcelShopId' => $parcelShopId,
            'services' => $this->services->with(['shopDelivery' => true]),
        ]);
    }

    /**
     * Delivery by 10:00 (guaranteed service, availability depends on the postal code).
     */
    public function withDeliveryBy10(): self
    {
        return $this->with(['services' => $this->services->with(['deliveryBy10' => true])]);
    }

    /**
     * Delivery by 12:00 (guaranteed service, availability depends on the postal code).
     */
    public function withDeliveryBy12(): self
    {
        return $this->with(['services' => $this->services->with(['deliveryBy12' => true])]);
    }

    /**
     * Saturday delivery (guaranteed service, availability depends on the postal code).
     */
    public function withSaturdayDelivery(): self
    {
        return $this->with(['services' => $this->services->with(['saturday' => true])]);
    }

    /**
     * The receiver pays for the delivery (EXW).
     */
    public function receiverPays(): self
    {
        return $this->with(['services' => $this->services->with(['exw' => true])]);
    }

    /**
     * Return of signed documents (ROD).
     */
    public function withDocumentReturn(): self
    {
        return $this->with(['services' => $this->services->with(['rod' => true])]);
    }

    /**
     * ShopReturn (SRS): the parcel can be returned at any ParcelShop.
     */
    public function withShopReturn(): self
    {
        return $this->with(['services' => $this->services->with(['shopReturn' => true])]);
    }

    /**
     * Delivery to the receiver in person or to a defined place in a company (DAW).
     */
    public function withDeliveryAtWork(string $name, ?string $building = null, ?string $floor = null, ?string $room = null, ?string $phone = null): self
    {
        return $this->with([
            'deliveryAtWork' => array_filter(
                ['name' => $name, 'building' => $building, 'floor' => $floor, 'room' => $room, 'phone' => $phone],
                static fn(?string $item): bool => $item !== null && $item !== '',
            ),
            'services' => $this->services->with(['daw' => true]),
        ]);
    }

    /**
     * Total weight of the parcels in kilograms.
     */
    public function totalWeight(): float
    {
        return round(array_sum(array_map(static fn(Parcel $parcel): float => $parcel->weight, $this->parcels)), 2);
    }

    /**
     * Numbers of the parcels that have one.
     *
     * @return list<string>
     */
    public function parcelNumbers(): array
    {
        return array_values(array_filter(array_map(static fn(Parcel $parcel): ?string => $parcel->number, $this->parcels), static fn(?string $item): bool => $item !== null));
    }

    /**
     * Consign structure sent to adePreparingBox_Insert.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidConsignment When the data cannot be accepted by ADE.
     */
    public function toArray(): array
    {
        $this->validate();

        return array_filter([
            ...$this->receiver->toReceiverArray(),
            'references' => $this->references,
            'notes' => $this->notes,
            'quantity' => count($this->parcels),
            'weight' => $this->totalWeight(),
            'date' => $this->date,
            'pfc' => $this->pfc,
            'sendaddr' => $this->sender?->toSenderArray(),
            'srv_bool' => $this->services->isEmpty() ? null : $this->services->toArray(),
            'srv_daw' => $this->services->daw ? $this->deliveryAtWork : null,
            'srv_sds' => $this->services->shopDelivery && $this->parcelShopId !== null ? ['id' => $this->parcelShopId] : null,
            'parcels' => ['items' => array_map(static fn(Parcel $parcel): array => $parcel->toArray(), $this->parcels)],
        ], static fn(mixed $item): bool => $item !== null);
    }

    /**
     * @param array<array-key, mixed> $data Consign structure.
     */
    public static function fromArray(array $data, ?int $id = null): self
    {
        $sds = Field::array($data, 'srv_sds');
        $daw = array_filter(array_map(
            static fn(mixed $item): ?string => is_scalar($item) && trim((string) $item) !== '' ? trim((string) $item) : null,
            Field::array($data, 'srv_daw'),
        ), static fn(?string $item): bool => $item !== null);
        $sender = Field::array($data, 'sendaddr');

        return new self(
            receiver: Address::fromArray($data),
            parcels: array_map(Parcel::fromArray(...), Soap::items($data['parcels'] ?? null)),
            services: Services::fromArray(Field::array($data, 'srv_bool'), Field::string($data, 'srv_ade')),
            references: Field::string($data, 'references'),
            notes: Field::string($data, 'notes'),
            date: Field::string($data, 'date'),
            pfc: Field::string($data, 'pfc'),
            sender: Field::string($sender, 'name1') !== null ? Address::fromArray($sender, '') : null,
            parcelShopId: Field::string($sds, 'id'),
            deliveryAtWork: $daw !== [] ? array_map(strval(...), $daw) : null,
            id: $id,
            quantity: Field::int($data, 'quantity'),
            weight: Field::float($data, 'weight'),
            parcelShop: Field::string($sds, 'id') !== null ? ParcelShop::fromArray($sds) : null,
        );
    }

    /**
     * @throws InvalidConsignment
     */
    private function validate(): void
    {
        if ($this->parcels === []) {
            throw InvalidConsignment::because('add at least one parcel with withParcel().');
        }

        foreach ($this->parcels as $parcel) {
            if ($parcel->weight < 0.01) {
                throw InvalidConsignment::because(sprintf('the parcel weight %s kg is below the 0.01 kg minimum.', $parcel->weight));
            }

            if ($parcel->reference !== null && mb_strlen($parcel->reference) > self::REFERENCES_LIMIT) {
                throw InvalidConsignment::because(sprintf('parcel references are limited to %d characters.', self::REFERENCES_LIMIT));
            }
        }

        if ($this->references !== null && mb_strlen($this->references) > self::REFERENCES_LIMIT) {
            throw InvalidConsignment::because(sprintf('references are limited to %d characters.', self::REFERENCES_LIMIT));
        }

        if ($this->services->cod && ($this->services->codAmount === null || $this->services->codAmount <= 0)) {
            throw InvalidConsignment::because('the COD amount must be greater than zero.');
        }

        if ($this->services->shopDelivery) {
            if ($this->parcelShopId === null || trim($this->parcelShopId) === '') {
                throw InvalidConsignment::because('ShopDelivery requires a ParcelShop identifier.');
            }

            if ($this->receiver->phone === null && $this->receiver->contact === null) {
                throw InvalidConsignment::because('ShopDelivery requires the receiver phone or e-mail.');
            }
        }

        if ($this->services->daw && ($this->deliveryAtWork['name'] ?? '') === '') {
            throw InvalidConsignment::because('delivery at work (DAW) requires the name of the person; use withDeliveryAtWork().');
        }
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function with(array $changes): self
    {
        /** @var array<string, mixed> $properties */
        $properties = array_merge(get_object_vars($this), $changes);

        return new self(...$properties);
    }
}
