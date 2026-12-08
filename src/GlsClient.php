<?php

declare(strict_types=1);

namespace Beziworld\Gls;

use Beziworld\Gls\Data\Consignment;
use Beziworld\Gls\Data\Document;
use Beziworld\Gls\Data\ParcelShop;
use Beziworld\Gls\Data\ParcelWeightLimits;
use Beziworld\Gls\Data\Pickup;
use Beziworld\Gls\Data\Services;
use Beziworld\Gls\Exceptions\ApiException;
use Beziworld\Gls\Exceptions\ConnectionException;
use Beziworld\Gls\Support\Field;
use Beziworld\Gls\Support\HttpLogger;
use Beziworld\Gls\Support\Soap;
use Beziworld\Gls\Support\TrackingUrl;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\ConnectionException as HttpConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Psr\Log\LoggerInterface;

/**
 * GLS Poland ADE-Plus WebAPI 2 client for one account (SOAP, document/literal).
 *
 * Sessions: the client logs in on the first call and reuses the session
 * identifier, which ADE keeps valid for 30 minutes after the last call. By
 * default the identifier is kept in memory only, as the ADE guidelines ask
 * not to persist it; a cache store can be configured to share it between
 * processes. When ADE reports an expired or unknown session
 * (err_sess_expired, err_sess_not_found), the client logs in again and
 * repeats the call once: such a fault guarantees that the operation was not
 * executed.
 *
 * Retries: connection errors, HTTP 429 and 5xx responses without a SOAP
 * fault are retried with an exponential delay only for the operations in
 * RETRYABLE_OPERATIONS (logins, reads, labels, receipts and dictionaries).
 * Operations that create, delete or order something (adePreparingBox_Insert,
 * adePreparingBox_DeleteConsign, adePreparingBox_DeleteParcel,
 * adePickup_Create, adeCourier_Order) are never repeated after a transport
 * error, because they are not idempotent.
 *
 * Workflow: consignments are added to the preparing box ("przygotowalnia"),
 * labels can be printed from there, and a pickup confirmation ("potwierdzenie
 * nadania") moves selected consignments out of the preparing box for the
 * courier. Consignments get new identifiers on the pickup confirmation.
 */
final class GlsClient
{
    /**
     * ADE returns identifier lists in pages of at most this many items.
     */
    public const int PAGE_SIZE = 100;

    public const int PICKUP_DESCRIPTION_LIMIT = 40;

    /**
     * Operations that are safe to repeat after a transient failure.
     */
    public const array RETRYABLE_OPERATIONS = [
        'adeLogin',
        'adeLoginIntegrator',
        'adeLogout',
        'adePreparingBox_GetConsign',
        'adePreparingBox_GetConsignIDs',
        'adePreparingBox_GetConsignLabels',
        'adePreparingBox_GetConsignLabelsExt',
        'adePreparingBox_GetConsignsLabels',
        'adePickup_Get',
        'adePickup_GetIDs',
        'adePickup_GetConsign',
        'adePickup_GetConsignIDs',
        'adePickup_GetConsignBinds',
        'adePickup_GetConsignLabels',
        'adePickup_GetLabels',
        'adePickup_GetParcelsLabels',
        'adePickup_GetReceipt',
        'adePickup_ParcelNumberSearch',
        'adeServices_GetAllowed',
        'adeServices_GetGuaranteed',
        'adeServices_GetMaxCOD',
        'adeServices_GetMaxParcelWeights',
        'adeServices_GetCountriesSDS',
        'adeZip_GetCity',
        'adeZip_GetCities',
        'adeParcelShop3_SearchByZip',
        'adeParcelShop_SearchByID',
        'adeParcelShop3_GetByCountry',
        'adeTrackID_Get',
        'adePOD_Get',
    ];

    private ?string $session = null;

    public function __construct(
        private readonly HttpFactory $http,
        private readonly GlsConfig $config,
        private readonly ?CacheFactory $cache = null,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    public function config(): GlsConfig
    {
        return $this->config;
    }

    /**
     * Logs in (adeLogin, or adeLoginIntegrator when an integrator key is configured) and stores the new session.
     *
     * @throws Exceptions\AuthenticationException When ADE rejects the credentials.
     */
    public function login(): string
    {
        $operation = $this->config->integrator !== null ? 'adeLoginIntegrator' : 'adeLogin';
        $result = $this->send($operation, array_filter([
            'user_name' => $this->config->username,
            'user_password' => $this->config->password,
            'integrator' => $this->config->integrator,
        ], static fn(?string $item): bool => $item !== null));

        $session = Field::string(Field::array($result, 'return'), 'session') ?? throw ApiException::unexpected($operation, 'return.session');

        $this->session = $session;
        $this->store()?->put($this->config->sessionKey(), $session, $this->config->sessionTtl);

        return $session;
    }

    /**
     * Current session identifier; logs in when there is none.
     */
    public function sessionId(): string
    {
        if ($this->session !== null) {
            return $this->session;
        }

        $cached = $this->store()?->get($this->config->sessionKey());

        if (is_string($cached) && $cached !== '') {
            return $this->session = $cached;
        }

        return $this->login();
    }

    /**
     * Ends the session (adeLogout). A session that has already expired is ignored.
     */
    public function logout(): void
    {
        $session = $this->session ?? $this->store()?->get($this->config->sessionKey());
        $this->forgetSession();

        if (! is_string($session) || $session === '') {
            return;
        }

        try {
            $this->send('adeLogout', ['session' => $session]);
        } catch (ApiException $exception) {
            if (! $exception->isSessionError()) {
                throw $exception;
            }
        }
    }

    /**
     * Forgets the session identifier without calling ADE.
     */
    public function forgetSession(): void
    {
        $this->session = null;
        $this->store()?->forget($this->config->sessionKey());
    }

    /**
     * Adds a consignment to the preparing box (adePreparingBox_Insert) and returns its identifier.
     *
     * Parcels receive numbers when labels are printed or the pickup
     * confirmation is created.
     *
     * @throws Exceptions\InvalidConsignment When the consignment is incomplete.
     */
    public function createConsignment(Consignment $consignment): int
    {
        return $this->identifier('adePreparingBox_Insert', ['consign_prep_data' => $consignment->toArray()]);
    }

    /**
     * Consignment from the preparing box.
     */
    public function consignment(int $id): Consignment
    {
        return Consignment::fromArray($this->returned('adePreparingBox_GetConsign', ['id' => $id]), $id);
    }

    /**
     * Identifiers of every consignment in the preparing box, newest first.
     *
     * @return list<int>
     */
    public function consignmentIds(): array
    {
        return $this->paginate('adePreparingBox_GetConsignIDs');
    }

    /**
     * Deletes a consignment from the preparing box and returns its identifier.
     *
     * Deleting a consignment whose parcels already have numbers permanently
     * consumes those numbers from the account pool.
     */
    public function deleteConsignment(int $id): int
    {
        return $this->identifier('adePreparingBox_DeleteConsign', ['id' => $id]);
    }

    /**
     * Deletes the preparing box consignment containing the parcel number and returns the consignment identifier.
     */
    public function deleteConsignmentByParcel(string $parcelNumber): int
    {
        return $this->identifier('adePreparingBox_DeleteParcel', ['number' => $parcelNumber]);
    }

    /**
     * Labels of a preparing box consignment as one file; parcels without numbers receive them.
     *
     * @param string|null $mode Label mode (see README); the configured default when null.
     */
    public function labels(int $consignmentId, ?string $mode = null): Document
    {
        $mode ??= $this->config->labelMode;

        return $this->document('adePreparingBox_GetConsignLabels', ['id' => $consignmentId, 'mode' => $mode], 'labels', $mode);
    }

    /**
     * Labels of a preparing box consignment, one document per parcel, with the parcel numbers.
     *
     * @return list<Document>
     */
    public function parcelLabels(int $consignmentId, ?string $mode = null): array
    {
        $mode ??= $this->config->labelMode;
        $result = $this->returned('adePreparingBox_GetConsignLabelsExt', ['id' => $consignmentId, 'mode' => $mode]);

        return array_map(
            static fn(array $label): Document => Document::fromBase64(Field::string($label, 'file') ?? '', $mode, Field::string($label, 'number')),
            Soap::items($result),
        );
    }

    /**
     * Labels of several preparing box consignments as one file.
     *
     * @param list<int> $consignmentIds
     */
    public function consignmentsLabels(array $consignmentIds, ?string $mode = null): Document
    {
        $mode ??= $this->config->labelMode;

        return $this->document('adePreparingBox_GetConsignsLabels', ['consigns_ids' => ['items' => $consignmentIds], 'mode' => $mode], 'labels', $mode);
    }

    /**
     * Creates a pickup confirmation from preparing box consignments (adePickup_Create) and returns its identifier.
     *
     * This step cannot be undone: the consignments leave the preparing box
     * and receive new identifiers (see pickupConsignmentMap()).
     *
     * @param list<int> $consignmentIds
     */
    public function createPickup(array $consignmentIds, ?string $description = null): int
    {
        $description ??= 'Pickup ' . CarbonImmutable::now($this->config->timezone)->format('Y-m-d H:i');

        return $this->identifier('adePickup_Create', [
            'consigns_ids' => ['items' => $consignmentIds],
            'desc' => mb_substr($description, 0, self::PICKUP_DESCRIPTION_LIMIT),
        ]);
    }

    public function pickup(int $id): Pickup
    {
        return Pickup::fromArray($id, $this->returned('adePickup_Get', ['id' => $id]), $this->config->timezone);
    }

    /**
     * Identifiers of every pickup confirmation, newest first.
     *
     * @return list<int>
     */
    public function pickupIds(): array
    {
        return $this->paginate('adePickup_GetIDs');
    }

    /**
     * Identifiers of the consignments on a pickup confirmation, newest first.
     *
     * @return list<int>
     */
    public function pickupConsignmentIds(int $pickupId): array
    {
        return $this->paginate('adePickup_GetConsignIDs', ['id' => $pickupId]);
    }

    /**
     * Identifiers of the consignments on a pickup confirmation, keyed by their former preparing box identifiers.
     *
     * @return array<int, int>
     */
    public function pickupConsignmentMap(int $pickupId): array
    {
        $map = [];

        foreach (Soap::items($this->returned('adePickup_GetConsignBinds', ['id' => $pickupId])) as $bind) {
            $source = Field::int($bind, 'id_src');
            $target = Field::int($bind, 'id');

            if ($source !== null && $target !== null) {
                $map[$source] = $target;
            }
        }

        return $map;
    }

    /**
     * Consignment from a pickup confirmation, with parcel numbers.
     */
    public function pickupConsignment(int $consignmentId): Consignment
    {
        return Consignment::fromArray($this->returned('adePickup_GetConsign', ['id' => $consignmentId]), $consignmentId);
    }

    /**
     * Printable pickup confirmation document.
     *
     * @param string|null $mode with_barcodes, condensed or condensed_description_of_pickup; the configured default when null.
     */
    public function pickupReceipt(int $pickupId, ?string $mode = null): Document
    {
        $mode ??= $this->config->receiptMode;

        return $this->document('adePickup_GetReceipt', ['id' => $pickupId, 'mode' => $mode], 'receipt', $mode);
    }

    /**
     * Labels of every consignment on a pickup confirmation as one file.
     */
    public function pickupLabels(int $pickupId, ?string $mode = null): Document
    {
        $mode ??= $this->config->labelMode;

        return $this->document('adePickup_GetLabels', ['id' => $pickupId, 'mode' => $mode], 'labels', $mode);
    }

    /**
     * Labels of one consignment from a pickup confirmation.
     */
    public function pickupConsignmentLabels(int $consignmentId, ?string $mode = null): Document
    {
        $mode ??= $this->config->labelMode;

        return $this->document('adePickup_GetConsignLabels', ['id' => $consignmentId, 'mode' => $mode], 'labels', $mode);
    }

    /**
     * Labels of parcels on any pickup confirmation, by parcel number, as one file.
     *
     * @param list<string> $parcelNumbers
     */
    public function parcelsLabels(array $parcelNumbers, ?string $mode = null): Document
    {
        $mode ??= $this->config->labelMode;

        return $this->document('adePickup_GetParcelsLabels', ['numbers' => ['items' => $parcelNumbers], 'mode' => $mode], 'labels', $mode);
    }

    /**
     * Consignment containing a parcel number, searched among all pickup confirmations.
     */
    public function findParcel(string $parcelNumber): Consignment
    {
        return Consignment::fromArray($this->returned('adePickup_ParcelNumberSearch', ['number' => $parcelNumber]));
    }

    /**
     * Orders a courier for a pickup date (adeCourier_Order), for accounts without regular pickups.
     *
     * Only one order per company and pickup date is accepted, at the earliest for the next working day.
     */
    public function orderCourier(int $parcels, DateTimeInterface|string $date, bool $emailNotification = false): bool
    {
        $result = $this->returned('adeCourier_Order', [
            'parcelamount' => $parcels,
            'date' => CarbonImmutable::parse($date)->format('Y-m-d'),
            'emailnotification' => $emailNotification,
        ]);

        return Field::bool($result, 'value');
    }

    /**
     * Additional services available to the account.
     */
    public function allowedServices(): Services
    {
        return self::services($this->returned('adeServices_GetAllowed'));
    }

    /**
     * Guaranteed services (10:00, 12:00, Saturday) available for a Polish postal code.
     */
    public function guaranteedServices(string $zipcode): Services
    {
        return self::services($this->returned('adeServices_GetGuaranteed', ['zipcode' => trim($zipcode)]));
    }

    /**
     * Maximum cash on delivery amount for the account, in PLN.
     */
    public function maxCod(): float
    {
        return Field::float($this->returned('adeServices_GetMaxCOD'), 'max_cod') ?? 0.0;
    }

    public function maxParcelWeights(): ParcelWeightLimits
    {
        $result = $this->returned('adeServices_GetMaxParcelWeights');

        return new ParcelWeightLimits(
            national: Field::float($result, 'weight_max_national') ?? 0.0,
            international: Field::float($result, 'weight_max_international') ?? 0.0,
        );
    }

    /**
     * Countries where ShopDelivery (SDS) is available, as ISO 3166-1 alpha-2 codes.
     *
     * @return list<string>
     */
    public function shopDeliveryCountries(): array
    {
        return Soap::strings($this->returned('adeServices_GetCountriesSDS'));
    }

    /**
     * City of a postal code, or null when GLS does not know the postal code.
     */
    public function city(string $zipcode, string $country = 'PL'): ?string
    {
        try {
            return Field::string($this->returned('adeZip_GetCity', ['country' => strtoupper($country), 'zipcode' => trim($zipcode)]), 'city');
        } catch (ApiException $exception) {
            if ($exception->errorCode() === 'err_zipcode_not_found') {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * Every city served under a postal code.
     *
     * @return list<string>
     */
    public function cities(string $zipcode, string $country = 'PL'): array
    {
        try {
            return Soap::strings($this->returned('adeZip_GetCities', ['country' => strtoupper($country), 'zipcode' => trim($zipcode)]));
        } catch (ApiException $exception) {
            if ($exception->errorCode() === 'err_zipcode_not_found') {
                return [];
            }

            throw $exception;
        }
    }

    /**
     * Up to fifteen ParcelShops within 50 km of a postal code (and street), with their type (adeParcelShop3_SearchByZip).
     *
     * @param string $country AT, BE, DE, DK or PL.
     * @return list<ParcelShop>
     */
    public function parcelShops(string $zipcode, ?string $street = null, string $country = 'PL'): array
    {
        try {
            $result = $this->returned('adeParcelShop3_SearchByZip', array_filter([
                'country' => strtoupper($country),
                'zipcode' => trim($zipcode),
                'street' => $street,
            ], static fn(?string $item): bool => $item !== null && $item !== ''));
        } catch (ApiException $exception) {
            if ($exception->errorCode() === 'err_parcelshop_not_found_for_given_zipcode') {
                return [];
            }

            throw $exception;
        }

        return array_map(ParcelShop::fromArray(...), Soap::items($result));
    }

    /**
     * ParcelShop by identifier, or null when it does not exist.
     */
    public function parcelShop(string $id): ?ParcelShop
    {
        try {
            return ParcelShop::fromArray($this->returned('adeParcelShop_SearchByID', ['id' => $id]));
        } catch (ApiException $exception) {
            if ($exception->errorCode() === 'err_parcelshop_not_found') {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * Every ParcelShop in a country (large response; cache the result).
     *
     * @return list<ParcelShop>
     */
    public function parcelShopsInCountry(string $country = 'PL'): array
    {
        return array_map(ParcelShop::fromArray(...), Soap::items($this->returned('adeParcelShop3_GetByCountry', ['country' => strtoupper($country)])));
    }

    /**
     * TrackID of a parcel (adeTrackID_Get), or null when the parcel has none.
     */
    public function trackId(string $parcelNumber): ?string
    {
        try {
            return Field::string($this->returned('adeTrackID_Get', ['number' => $parcelNumber]), 'track_id');
        } catch (ApiException $exception) {
            if ($exception->errorCode() === 'err_no_track_id') {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * Proof of delivery (PDF) of a delivered parcel.
     */
    public function proofOfDelivery(string $parcelNumber): Document
    {
        return Document::fromBase64(Field::string($this->returned('adePOD_Get', ['number' => $parcelNumber]), 'file_pdf') ?? '', 'pod_pdf', $parcelNumber);
    }

    /**
     * Public GLS Poland tracking page of a parcel.
     *
     * @param string $language "pl" or "en".
     */
    public function trackingUrl(string $parcelNumber, string $language = 'pl'): string
    {
        return TrackingUrl::for($parcelNumber, $language);
    }

    /**
     * Calls any ADE operation with the current session; the session parameter is added automatically.
     *
     * @param array<string, mixed> $parameters
     * @return array<array-key, mixed> The content of the {operation}Response element.
     *
     * @throws ApiException
     * @throws ConnectionException
     */
    public function call(string $operation, array $parameters = []): array
    {
        try {
            return $this->send($operation, ['session' => $this->sessionId()] + $parameters);
        } catch (ApiException $exception) {
            if (! $exception->isSessionError()) {
                throw $exception;
            }

            $this->forgetSession();

            return $this->send($operation, ['session' => $this->login()] + $parameters);
        }
    }

    /**
     * Sends one SOAP request without session handling.
     *
     * @param array<string, mixed> $parameters
     * @return array<array-key, mixed>
     *
     * @throws ApiException
     * @throws ConnectionException
     */
    private function send(string $operation, array $parameters): array
    {
        $envelope = Soap::envelope($this->config->namespace(), $operation, $parameters);

        $request = $this->http->createPendingRequest()
            ->timeout($this->config->timeout)
            ->withHeaders(['SOAPAction' => '"' . $this->config->namespace() . '#' . $operation . '"'])
            ->withBody($envelope, 'text/xml; charset=utf-8');

        if ($this->logger !== null) {
            $request->withMiddleware(HttpLogger::middleware($this->logger, 'GLS ADE'));
        }

        if (in_array($operation, self::RETRYABLE_OPERATIONS, true)) {
            $request = $this->config->retryPolicy()->apply($request);
        }

        try {
            $response = $request->post($this->config->endpoint());
        } catch (HttpConnectionException $exception) {
            throw ConnectionException::during($operation, $exception);
        }

        $parsed = Soap::parse($response->body());

        // SOAP faults are delivered with HTTP 500; other error statuses come from the web server or a proxy.
        if (! $response->successful() && $response->status() !== 500) {
            throw ApiException::http($operation, $response->status());
        }

        if ($parsed['fault'] !== null) {
            throw ApiException::fault($operation, $parsed['fault']['code'], $parsed['fault']['message'], $parsed['fault']['detail'], $response->status());
        }

        return $parsed['body'];
    }

    /**
     * Content of the "return" element of an operation called with the session.
     *
     * @param array<string, mixed> $parameters
     * @return array<array-key, mixed>
     */
    private function returned(string $operation, array $parameters = []): array
    {
        return Field::array($this->call($operation, $parameters), 'return');
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function identifier(string $operation, array $parameters): int
    {
        return Field::int($this->returned($operation, $parameters), 'id') ?? throw ApiException::unexpected($operation, 'return.id');
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function document(string $operation, array $parameters, string $element, string $mode): Document
    {
        $payload = Field::string($this->returned($operation, $parameters), $element) ?? throw ApiException::unexpected($operation, 'return.' . $element);

        return Document::fromBase64($payload, $mode);
    }

    /**
     * Walks an identifier list returned in pages of 100, descending, using id_start.
     *
     * @param array<string, mixed> $parameters
     * @return list<int>
     */
    private function paginate(string $operation, array $parameters = []): array
    {
        $ids = [];
        $start = 0;

        do {
            $page = array_map(intval(...), Soap::strings($this->returned($operation, $parameters + ['id_start' => $start])));
            $ids = [...$ids, ...$page];
            $last = $page !== [] ? $page[count($page) - 1] : null;

            if ($last === null || ($start !== 0 && $last >= $start)) {
                break;
            }

            $start = $last;
        } while (count($page) >= self::PAGE_SIZE);

        return $ids;
    }

    /**
     * @param array<array-key, mixed> $result Services structure.
     */
    private static function services(array $result): Services
    {
        return Services::fromArray(Field::array($result, 'srv_bool'), Field::string($result, 'srv_ade'));
    }

    private function store(): ?Cache
    {
        if ($this->cache === null || $this->config->sessionStore === null) {
            return null;
        }

        return $this->cache->store($this->config->sessionStore);
    }
}
