<?php

declare(strict_types=1);

namespace Beziworld\Gls\Data;

use Beziworld\Gls\Support\Field;

/**
 * Postal address of a receiver or sender.
 *
 * ADE splits the name into three lines of up to 40 characters (name1 is
 * required); the city is limited to 30 characters, the street (with the
 * building and apartment number) to 46, the phone to 20 and the contact
 * (e-mail or contact person) to 80. The country is an ISO 3166-1 alpha-2
 * code. A phone or an e-mail is required for ShopDelivery (SDS).
 */
final readonly class Address
{
    public function __construct(
        public string $name,
        public string $zipcode,
        public string $city,
        public string $street,
        public string $country = 'PL',
        public ?string $name2 = null,
        public ?string $name3 = null,
        public ?string $phone = null,
        public ?string $contact = null,
    ) {}

    /**
     * Receiver fields of the Consign structure (prefixed with "r").
     *
     * @return array<string, string|null>
     */
    public function toReceiverArray(): array
    {
        return [
            'rname1' => $this->name,
            'rname2' => $this->name2,
            'rname3' => $this->name3,
            'rcountry' => strtoupper($this->country),
            'rzipcode' => trim($this->zipcode),
            'rcity' => $this->city,
            'rstreet' => $this->street,
            'rphone' => $this->phone,
            'rcontact' => $this->contact,
        ];
    }

    /**
     * SenderAddress structure; every element is required by the schema, so empty lines are sent as empty strings.
     *
     * @return array<string, string>
     */
    public function toSenderArray(): array
    {
        return [
            'name1' => $this->name,
            'name2' => $this->name2 ?? '',
            'name3' => $this->name3 ?? '',
            'country' => strtoupper($this->country),
            'zipcode' => trim($this->zipcode),
            'city' => $this->city,
            'street' => $this->street,
        ];
    }

    /**
     * @param array<array-key, mixed> $data Consign fields (prefix "r") or a SenderAddress structure (prefix "").
     */
    public static function fromArray(array $data, string $prefix = 'r'): self
    {
        return new self(
            name: Field::string($data, $prefix . 'name1') ?? '',
            zipcode: Field::string($data, $prefix . 'zipcode') ?? '',
            city: Field::string($data, $prefix . 'city') ?? '',
            street: Field::string($data, $prefix . 'street') ?? '',
            country: Field::string($data, $prefix . 'country') ?? 'PL',
            name2: Field::string($data, $prefix . 'name2'),
            name3: Field::string($data, $prefix . 'name3'),
            phone: Field::string($data, $prefix . 'phone'),
            contact: Field::string($data, $prefix . 'contact'),
        );
    }
}
