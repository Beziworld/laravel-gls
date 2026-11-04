<?php

declare(strict_types=1);

namespace Beziworld\Gls\Data;

/**
 * Maximum weight of a single parcel for the account, in kilograms.
 */
final readonly class ParcelWeightLimits
{
    public function __construct(
        public float $national,
        public float $international,
    ) {}
}
