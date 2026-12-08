<?php

declare(strict_types=1);

namespace Beziworld\Gls\Facades;

use Beziworld\Gls\GlsManager;
use Beziworld\Gls\Testing\GlsFake;
use Closure;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \Beziworld\Gls\GlsClient connection(?string $name = null)
 * @method static \Beziworld\Gls\GlsClient using(\Beziworld\Gls\GlsConfig|array<string, mixed> $config)
 * @method static list<string> connectionNames()
 * @method static void logoutAll()
 * @method static void purge(?string $name = null)
 * @method static \Beziworld\Gls\GlsConfig config()
 * @method static string login()
 * @method static string sessionId()
 * @method static void logout()
 * @method static void forgetSession()
 * @method static int createConsignment(\Beziworld\Gls\Data\Consignment $consignment)
 * @method static \Beziworld\Gls\Data\Consignment consignment(int $id)
 * @method static list<int> consignmentIds()
 * @method static int deleteConsignment(int $id)
 * @method static int deleteConsignmentByParcel(string $parcelNumber)
 * @method static \Beziworld\Gls\Data\Document labels(int $consignmentId, ?string $mode = null)
 * @method static list<\Beziworld\Gls\Data\Document> parcelLabels(int $consignmentId, ?string $mode = null)
 * @method static \Beziworld\Gls\Data\Document consignmentsLabels(list<int> $consignmentIds, ?string $mode = null)
 * @method static int createPickup(list<int> $consignmentIds, ?string $description = null)
 * @method static \Beziworld\Gls\Data\Pickup pickup(int $id)
 * @method static list<int> pickupIds()
 * @method static list<int> pickupConsignmentIds(int $pickupId)
 * @method static array<int, int> pickupConsignmentMap(int $pickupId)
 * @method static \Beziworld\Gls\Data\Consignment pickupConsignment(int $consignmentId)
 * @method static \Beziworld\Gls\Data\Document pickupReceipt(int $pickupId, ?string $mode = null)
 * @method static \Beziworld\Gls\Data\Document pickupLabels(int $pickupId, ?string $mode = null)
 * @method static \Beziworld\Gls\Data\Document pickupConsignmentLabels(int $consignmentId, ?string $mode = null)
 * @method static \Beziworld\Gls\Data\Document parcelsLabels(list<string> $parcelNumbers, ?string $mode = null)
 * @method static \Beziworld\Gls\Data\Consignment findParcel(string $parcelNumber)
 * @method static bool orderCourier(int $parcels, \DateTimeInterface|string $date, bool $emailNotification = false)
 * @method static \Beziworld\Gls\Data\Services allowedServices()
 * @method static \Beziworld\Gls\Data\Services guaranteedServices(string $zipcode)
 * @method static float maxCod()
 * @method static \Beziworld\Gls\Data\ParcelWeightLimits maxParcelWeights()
 * @method static list<string> shopDeliveryCountries()
 * @method static ?string city(string $zipcode, string $country = 'PL')
 * @method static list<string> cities(string $zipcode, string $country = 'PL')
 * @method static list<\Beziworld\Gls\Data\ParcelShop> parcelShops(string $zipcode, ?string $street = null, string $country = 'PL')
 * @method static ?\Beziworld\Gls\Data\ParcelShop parcelShop(string $id)
 * @method static list<\Beziworld\Gls\Data\ParcelShop> parcelShopsInCountry(string $country = 'PL')
 * @method static ?string trackId(string $parcelNumber)
 * @method static \Beziworld\Gls\Data\Document proofOfDelivery(string $parcelNumber)
 * @method static string trackingUrl(string $parcelNumber, string $language = 'pl')
 * @method static array<array-key, mixed> call(string $operation, array<string, mixed> $parameters = [])
 *
 * @see GlsManager
 * @see \Beziworld\Gls\GlsClient
 */
final class Gls extends Facade
{
    /**
     * Replaces GLS ADE HTTP responses with canned ones for the current test.
     *
     * @param array<string, mixed> $responses Overrides keyed by an API path pattern, see GlsFake::fake().
     */
    public static function fake(array $responses = []): GlsFake
    {
        return self::testDouble()->fake($responses);
    }

    /**
     * @param (Closure(\Illuminate\Http\Client\Request): bool)|null $callback
     */
    public static function assertSent(?Closure $callback = null): void
    {
        self::testDouble()->assertSent($callback);
    }

    /**
     * @param (Closure(\Illuminate\Http\Client\Request): bool)|null $callback
     */
    public static function assertNotSent(?Closure $callback = null): void
    {
        self::testDouble()->assertNotSent($callback);
    }

    public static function assertSentCount(int $count): void
    {
        self::testDouble()->assertSentCount($count);
    }

    public static function assertNothingSent(): void
    {
        self::testDouble()->assertNothingSent();
    }

    /**
     * @param (Closure(string): bool)|null $callback
     */
    public static function assertShipmentCreated(?Closure $callback = null): void
    {
        self::testDouble()->assertShipmentCreated($callback);
    }

    public static function assertLabelRequested(?int $consignmentId = null): void
    {
        self::testDouble()->assertLabelRequested($consignmentId);
    }

    public static function assertPickupOrdered(): void
    {
        self::testDouble()->assertPickupOrdered();
    }

    /**
     * @param (Closure(\Illuminate\Http\Client\Request): bool)|null $callback
     * @return \Illuminate\Support\Collection<int, \Illuminate\Http\Client\Request>
     */
    public static function recorded(?Closure $callback = null): \Illuminate\Support\Collection
    {
        return self::testDouble()->recorded($callback);
    }

    protected static function getFacadeAccessor(): string
    {
        return GlsManager::class;
    }

    /**
     * Test double covering the standard endpoints and every endpoint configured globally or per connection.
     */
    private static function testDouble(): GlsFake
    {
        $app = static::getFacadeApplication();
        $config = $app?->make('config')->get('gls', []);
        $endpoints = [];

        foreach ([$config, ...(is_array($config) && is_array($config['connections'] ?? null) ? array_values($config['connections']) : [])] as $options) {
            if (is_array($options) && is_string($endpoint = $options['endpoint'] ?? null) && trim($endpoint) !== '') {
                $endpoints[] = trim($endpoint);
            }
        }

        return new GlsFake($app?->make(HttpFactory::class) ?? new HttpFactory(), $endpoints);
    }
}
