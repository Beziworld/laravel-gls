<?php

declare(strict_types=1);

namespace Beziworld\Gls\Data;

use Beziworld\Gls\Support\Field;

/**
 * Additional services (ServicesBool structure) of a consignment, or the services available to an account.
 *
 * Abbreviations follow the ADE manual: COD cash on delivery, EXW receiver
 * pays, ROD document return, POD proof of delivery (withdrawn), EXC
 * exchange, IDENT identity check, DAW delivery at work, PS Pick and Ship,
 * PR Pick and Return, S10 and S12 delivery by 10:00 and 12:00, SAT Saturday
 * delivery, OW collection at a GLS depot, SRS ShopReturn, SDS ShopDelivery
 * to a ParcelShop, CDX international cash on delivery (currently not
 * available) and ADO addressee only (iControl only). The ADE notation of
 * the services (for example "COD 120.00PLN,12:00"), returned by the API, is
 * kept in $ade.
 */
final readonly class Services
{
    /**
     * Mapping of the ServicesBool flag names to the properties of this class.
     */
    private const array FLAGS = [
        'cod' => 'cod',
        'exw' => 'exw',
        'rod' => 'rod',
        'pod' => 'pod',
        'exc' => 'exc',
        'ident' => 'ident',
        'daw' => 'daw',
        'ps' => 'pickAndShip',
        'pr' => 'pickAndReturn',
        's10' => 'deliveryBy10',
        's12' => 'deliveryBy12',
        'sat' => 'saturday',
        'ow' => 'depotCollection',
        'srs' => 'shopReturn',
        'sds' => 'shopDelivery',
        'cdx' => 'cdx',
        'ado' => 'addresseeOnly',
    ];

    public function __construct(
        public bool $cod = false,
        public ?float $codAmount = null,
        public bool $exw = false,
        public bool $rod = false,
        public bool $pod = false,
        public bool $exc = false,
        public bool $ident = false,
        public bool $daw = false,
        public bool $pickAndShip = false,
        public bool $pickAndReturn = false,
        public bool $deliveryBy10 = false,
        public bool $deliveryBy12 = false,
        public bool $saturday = false,
        public bool $depotCollection = false,
        public bool $shopReturn = false,
        public bool $shopDelivery = false,
        public bool $cdx = false,
        public ?float $cdxAmount = null,
        public ?string $cdxCurrency = null,
        public bool $addresseeOnly = false,
        public ?string $ade = null,
    ) {}

    /**
     * Copy with the given properties changed.
     *
     * @param array<string, mixed> $changes Property names of this class.
     */
    public function with(array $changes): self
    {
        /** @var array<string, mixed> $properties */
        $properties = array_merge(get_object_vars($this), $changes);

        return new self(...$properties);
    }

    /**
     * ServicesBool structure with the enabled flags only.
     *
     * @return array<string, bool|float|string>
     */
    public function toArray(): array
    {
        $flags = [];

        foreach (self::FLAGS as $flag => $property) {
            if ($this->{$property} === true) {
                $flags[$flag] = true;
            }
        }

        if ($this->cod && $this->codAmount !== null) {
            $flags['cod_amount'] = round($this->codAmount, 2);
        }

        if ($this->cdx && $this->cdxAmount !== null) {
            $flags['cdx_amount'] = round($this->cdxAmount, 2);
        }

        if ($this->cdx && $this->cdxCurrency !== null) {
            $flags['cdx_currency'] = strtoupper($this->cdxCurrency);
        }

        return $flags;
    }

    /**
     * @param array<array-key, mixed> $flags ServicesBool structure.
     */
    public static function fromArray(array $flags, ?string $ade = null): self
    {
        $properties = ['ade' => $ade];

        foreach (self::FLAGS as $flag => $property) {
            $properties[$property] = Field::bool($flags, $flag);
        }

        $properties['codAmount'] = Field::float($flags, 'cod_amount');
        $properties['cdxAmount'] = Field::float($flags, 'cdx_amount');
        $properties['cdxCurrency'] = Field::string($flags, 'cdx_currency');

        return new self(...$properties);
    }

    /**
     * ServicesBool flag names of the enabled services, for example ["cod", "s12", "sds"].
     *
     * @return list<string>
     */
    public function enabled(): array
    {
        return array_keys(array_filter($this->toArray(), static fn(mixed $flag): bool => $flag === true));
    }

    /**
     * Whether a service is enabled, by its ServicesBool flag name ("cod", "s10", "sds", ...).
     */
    public function has(string $flag): bool
    {
        return in_array(strtolower($flag), $this->enabled(), true);
    }

    public function isEmpty(): bool
    {
        return $this->enabled() === [];
    }
}
