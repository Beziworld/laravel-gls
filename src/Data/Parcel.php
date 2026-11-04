<?php

declare(strict_types=1);

namespace Beziworld\Gls\Data;

use Beziworld\Gls\Support\Field;

/**
 * Single parcel of a consignment.
 *
 * The weight is given in kilograms (at least 0.01 kg) and the reference is
 * printed on the label (up to 25 characters). The 11-digit parcel number is
 * assigned by GLS when labels are generated or the pickup confirmation is
 * created; it is null for parcels that have no number yet.
 */
final readonly class Parcel
{
    public function __construct(
        public float $weight,
        public ?string $reference = null,
        public ?string $number = null,
        public ?string $services = null,
    ) {}

    /**
     * @return array<string, float|string|null>
     */
    public function toArray(): array
    {
        return [
            'reference' => $this->reference,
            'weight' => round($this->weight, 2),
        ];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            weight: Field::float($data, 'weight') ?? 0.0,
            reference: Field::string($data, 'reference'),
            number: Field::string($data, 'number'),
            services: Field::string($data, 'srv_ade'),
        );
    }
}
