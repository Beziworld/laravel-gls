<?php

declare(strict_types=1);

namespace Beziworld\Gls\Testing;

use Beziworld\Gls\GlsConfig;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Assert as PHPUnit;

/**
 * Test double for applications that use the GLS ADE-Plus client.
 *
 * It works at the HTTP layer: it answers every ADE operation, taken from the
 * SOAPAction header, with a canned SOAP envelope on the sandbox and
 * production endpoints and on every endpoint configured for a connection,
 * so the real clients, the session handling and the data objects run
 * unchanged while no request leaves the test. An operation without a canned
 * response is answered with a SOAP fault. Assertions inspect only the
 * requests sent to ADE.
 */
final class GlsFake
{
    public const int CONSIGNMENT_ID = 1234;

    public const int PICKUP_ID = 77;

    public const string PARCEL_NUMBER = '12345678901';

    public const string SESSION = 'FAKE-SESSION';

    /** @var list<string> */
    private readonly array $endpoints;

    /**
     * @param list<string> $endpoints Additional endpoints, for example configured endpoint overrides.
     */
    public function __construct(private readonly HttpFactory $http, array $endpoints = [])
    {
        $this->endpoints = array_values(array_unique([GlsConfig::ENDPOINT_SANDBOX, GlsConfig::ENDPOINT_PRODUCTION, ...$endpoints]));
    }

    /**
     * Registers the canned responses.
     *
     * @param array<string, mixed> $responses Overrides keyed by operation name, such as "adeTrackID_Get". A string is
     *        the content of the "return" element (or a complete SOAP envelope); a PromiseInterface is used as it is; a
     *        Closure(Request) may return either. Overrides are matched before the defaults.
     */
    public function fake(array $responses = []): self
    {
        $answer = static function (Request $request) use ($responses): PromiseInterface {
            $operation = self::operation($request);
            $response = $responses[$operation] ?? self::defaults()[$operation] ?? null;

            if ($response instanceof Closure) {
                $response = $response($request);
            }

            if ($response instanceof PromiseInterface) {
                return $response;
            }

            if (! is_string($response)) {
                return HttpFactory::response(
                    self::envelope('<SOAP-ENV:Fault><faultcode>err_fake_no_response</faultcode><faultstring>No fake response for ' . $operation . '</faultstring><faultactor>' . $operation . '</faultactor></SOAP-ENV:Fault>'),
                    500,
                    ['Content-Type' => 'text/xml; charset=utf-8'],
                );
            }

            $body = str_contains($response, ':Envelope')
                ? $response
                : self::envelope('<ns1:' . $operation . 'Response><ns1:return>' . $response . '</ns1:return></ns1:' . $operation . 'Response>');

            return HttpFactory::response($body, 200, ['Content-Type' => 'text/xml; charset=utf-8']);
        };

        $this->http->fake(array_fill_keys($this->endpoints, $answer));

        return $this;
    }

    /**
     * Asserts that at least one ADE request matched the callback.
     *
     * @param (Closure(Request): bool)|null $callback
     */
    public function assertSent(?Closure $callback = null): void
    {
        PHPUnit::assertTrue($this->recorded($callback)->isNotEmpty(), 'No matching GLS ADE request was sent.');
    }

    /**
     * @param (Closure(Request): bool)|null $callback
     */
    public function assertNotSent(?Closure $callback = null): void
    {
        PHPUnit::assertTrue($this->recorded($callback)->isEmpty(), 'An unexpected GLS ADE request was sent.');
    }

    public function assertSentCount(int $count): void
    {
        PHPUnit::assertCount($count, $this->recorded(), sprintf('Expected %d GLS ADE requests, %d were sent.', $count, $this->recorded()->count()));
    }

    public function assertNothingSent(): void
    {
        $this->assertSentCount(0);
    }

    /**
     * Asserts that a consignment was added to the preparing box, optionally matching the SOAP body.
     *
     * @param (Closure(string): bool)|null $callback
     */
    public function assertShipmentCreated(?Closure $callback = null): void
    {
        $this->assertSent(static fn(Request $request): bool => self::operation($request) === 'adePreparingBox_Insert'
            && ($callback === null || $callback($request->body())));
    }

    /**
     * Asserts that labels were downloaded, optionally for the given consignment id.
     */
    public function assertLabelRequested(?int $consignmentId = null): void
    {
        $this->assertSent(static fn(Request $request): bool => str_contains(self::operation($request), 'Labels')
            && ($consignmentId === null || preg_match('#<ns1:(id|ids)>' . $consignmentId . '</ns1:\1>#', $request->body()) === 1
                || str_contains($request->body(), '<ns1:items>' . $consignmentId . '</ns1:items>')));
    }

    /**
     * Asserts that a pickup confirmation was created or a courier was ordered.
     */
    public function assertPickupOrdered(): void
    {
        $this->assertSent(static fn(Request $request): bool => in_array(self::operation($request), ['adePickup_Create', 'adeCourier_Order'], true));
    }

    /**
     * Requests sent to ADE, optionally filtered by the callback.
     *
     * @param (Closure(Request): bool)|null $callback
     * @return Collection<int, Request>
     */
    public function recorded(?Closure $callback = null): Collection
    {
        return $this->http->recorded()
            ->map(static fn(array $pair): Request => $pair[0])
            ->filter(fn(Request $request): bool => in_array($request->url(), $this->endpoints, true)
                && ($callback === null || $callback($request)))
            ->values();
    }

    /**
     * ADE operation of a request, taken from the SOAPAction header.
     */
    public static function operation(Request $request): string
    {
        $action = trim($request->header('SOAPAction')[0] ?? '', '"');
        $position = strrpos($action, '#');

        return $position === false ? '' : substr($action, $position + 1);
    }

    private static function envelope(string $body): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ns1="'
            . htmlspecialchars(GlsConfig::ENDPOINT_SANDBOX) . '"><SOAP-ENV:Body>' . $body . '</SOAP-ENV:Body></SOAP-ENV:Envelope>';
    }

    /**
     * Content of the "return" element per operation.
     *
     * @return array<string, string>
     */
    private static function defaults(): array
    {
        $pdf = base64_encode("%PDF-1.4\n% fake GLS document\n");
        $consignment = '<rname1>Jan Kowalski</rname1><rcountry>PL</rcountry><rzipcode>30-001</rzipcode><rcity>Kraków</rcity><rstreet>Długa 5</rstreet>'
            . '<references>ORDER-1</references><quantity>1</quantity><weight>1.5</weight>'
            . '<parcels><items><number>' . self::PARCEL_NUMBER . '</number><weight>1.5</weight></items></parcels>';

        return [
            'adeLogin' => '<session>' . self::SESSION . '</session>',
            'adeLoginIntegrator' => '<session>' . self::SESSION . '</session>',
            'adeLogout' => '<session>' . self::SESSION . '</session>',
            'adePreparingBox_Insert' => '<id>' . self::CONSIGNMENT_ID . '</id>',
            'adePreparingBox_GetConsign' => $consignment,
            'adePreparingBox_GetConsignIDs' => '<items>' . self::CONSIGNMENT_ID . '</items>',
            'adePreparingBox_DeleteConsign' => '<id>' . self::CONSIGNMENT_ID . '</id>',
            'adePreparingBox_DeleteParcel' => '<id>' . self::CONSIGNMENT_ID . '</id>',
            'adePreparingBox_GetConsignLabels' => '<labels>' . $pdf . '</labels>',
            'adePreparingBox_GetConsignLabelsExt' => '<items><number>' . self::PARCEL_NUMBER . '</number><file>' . $pdf . '</file></items>',
            'adePreparingBox_GetConsignsLabels' => '<labels>' . $pdf . '</labels>',
            'adePickup_Create' => '<id>' . self::PICKUP_ID . '</id>',
            'adePickup_Get' => '<desc>Pickup</desc><quantity>1</quantity><weight>1.5</weight><datetime>2026-11-04 14:25:02</datetime>',
            'adePickup_GetIDs' => '<items>' . self::PICKUP_ID . '</items>',
            'adePickup_GetConsignIDs' => '<items>9001</items>',
            'adePickup_GetConsignBinds' => '<items><id>9001</id><id_src>' . self::CONSIGNMENT_ID . '</id_src></items>',
            'adePickup_GetConsign' => $consignment,
            'adePickup_GetReceipt' => '<receipt>' . $pdf . '</receipt>',
            'adePickup_GetLabels' => '<labels>' . $pdf . '</labels>',
            'adePickup_GetConsignLabels' => '<labels>' . $pdf . '</labels>',
            'adePickup_GetParcelsLabels' => '<labels>' . $pdf . '</labels>',
            'adePickup_ParcelNumberSearch' => $consignment,
            'adeCourier_Order' => '<value>true</value>',
            'adeServices_GetAllowed' => '<srv_ade>COD,EXW,ROD,SDS</srv_ade><srv_bool><cod>true</cod><exw>true</exw><rod>true</rod><sds>true</sds></srv_bool>',
            'adeServices_GetGuaranteed' => '<srv_ade>12:00</srv_ade><srv_bool><s12>true</s12></srv_bool>',
            'adeServices_GetMaxCOD' => '<max_cod>5000.00</max_cod>',
            'adeServices_GetMaxParcelWeights' => '<weight_max_national>31.5</weight_max_national><weight_max_international>40</weight_max_international>',
            'adeServices_GetCountriesSDS' => '<items>PL</items>',
            'adeZip_GetCity' => '<city>Kraków</city>',
            'adeZip_GetCities' => '<items>Kraków</items>',
            'adeParcelShop3_SearchByZip' => '<items><id>PL1</id><type>1</type><name1>Kiosk</name1><zipcode>30-001</zipcode><city>Kraków</city></items>',
            'adeParcelShop_SearchByID' => '<id>PL1</id><type>1</type><name1>Kiosk</name1><zipcode>30-001</zipcode><city>Kraków</city>',
            'adeParcelShop3_GetByCountry' => '<items><id>PL1</id><type>1</type><name1>Kiosk</name1></items>',
            'adeTrackID_Get' => '<track_id>ZX12AB</track_id>',
            'adePOD_Get' => '<file_pdf>' . $pdf . '</file_pdf>',
        ];
    }
}
