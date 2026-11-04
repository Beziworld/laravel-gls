<?php

declare(strict_types=1);

namespace Beziworld\Gls\Data;

use Beziworld\Gls\Support\Field;
use Carbon\CarbonImmutable;

/**
 * Pickup confirmation ("potwierdzenie nadania"): the list of consignments handed over to the courier.
 */
final readonly class Pickup
{
    public function __construct(
        public int $id,
        public string $description,
        public int $quantity,
        public float $weight,
        public ?CarbonImmutable $createdAt,
    ) {}

    /**
     * @param array<array-key, mixed> $data Pickup structure.
     */
    public static function fromArray(int $id, array $data, string $timezone = 'Europe/Warsaw'): self
    {
        $datetime = Field::string($data, 'datetime');

        return new self(
            id: $id,
            description: Field::string($data, 'desc') ?? '',
            quantity: Field::int($data, 'quantity') ?? 0,
            weight: Field::float($data, 'weight') ?? 0.0,
            createdAt: $datetime !== null ? CarbonImmutable::parse($datetime, $timezone) : null,
        );
    }
}
