<?php

declare(strict_types=1);

use Beziworld\Gls\Data\Address;
use Beziworld\Gls\Data\Consignment;
use Beziworld\Gls\Exceptions\ApiException;
use Beziworld\Gls\Exceptions\ConnectionException;
use Beziworld\Gls\Facades\Gls;
use Beziworld\Gls\GlsConfig;
use Beziworld\Gls\GlsManager;
use Beziworld\Gls\Support\HttpLogger;
use Beziworld\Gls\Support\RetryPolicy;
use Beziworld\Gls\Testing\GlsFake;
use Beziworld\Gls\Tests\TestCase;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException as HttpConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\AssertionFailedError;

function glsConsignment(): Consignment
{
    return Consignment::to(new Address('Jan Kowalski', '30-001', 'Kraków', 'Długa 5'))->withParcel(1.5);
}

function reloadGls(): void
{
    app()->forgetInstance(GlsManager::class);
    Gls::clearResolvedInstances();
}

beforeEach(function (): void {
    config()->set('gls.retry.sleep', 1);
    reloadGls();
});

it('retries transient failures of logins and reads', function (): void {
    fakeAde([
        'adeLogin' => [Http::response('Bad gateway', 502), TestCase::returning('adeLogin', '<session>SESSION-1</session>')],
        'adeServices_GetMaxCOD' => [Http::response('Service unavailable', 503), Http::failedConnection(), TestCase::returning('adeServices_GetMaxCOD', '<max_cod>5000.00</max_cod>')],
    ]);

    expect(Gls::maxCod())->toBe(5000.0)
        ->and(sentFor('adeLogin'))->toHaveCount(2)
        ->and(sentFor('adeServices_GetMaxCOD'))->toHaveCount(3);
});

it('never retries operations that create, delete or order something', function (): void {
    fakeAde([
        'adePreparingBox_Insert' => Http::response('Service unavailable', 503),
        'adePreparingBox_DeleteConsign' => Http::response('Service unavailable', 503),
        'adePickup_Create' => Http::failedConnection(),
        'adeCourier_Order' => Http::response('Bad gateway', 502),
    ]);

    expect(fn() => Gls::createConsignment(glsConsignment()))->toThrow(ApiException::class)
        ->and(fn() => Gls::deleteConsignment(1))->toThrow(ApiException::class)
        ->and(fn() => Gls::createPickup([1]))->toThrow(ConnectionException::class)
        ->and(fn() => Gls::orderCourier(1, '2026-11-05'))->toThrow(ApiException::class)
        ->and(sentFor('adePreparingBox_Insert'))->toHaveCount(1)
        ->and(sentFor('adePreparingBox_DeleteConsign'))->toHaveCount(1)
        ->and(sentFor('adePickup_Create'))->toHaveCount(1)
        ->and(sentFor('adeCourier_Order'))->toHaveCount(1);
});

it('does not retry SOAP faults', function (): void {
    fakeAde(['adeZip_GetCities' => TestCase::fault('err_zipcode_incorrect', '', 'adeZip_GetCities')]);

    expect(fn() => Gls::cities('00-000'))->toThrow(ApiException::class, 'err_zipcode_incorrect')
        ->and(sentFor('adeZip_GetCities'))->toHaveCount(1);
});

it('reads retry settings, also per connection', function (): void {
    config()->set('gls.retry.attempts', 2);
    config()->set('gls.connections.second.retry', ['attempts' => 1]);
    fakeAde(['adeServices_GetMaxCOD' => Http::response('Bad gateway', 502)]);

    expect(fn() => Gls::maxCod())->toThrow(ApiException::class)
        ->and(sentFor('adeServices_GetMaxCOD'))->toHaveCount(2)
        ->and(fn() => Gls::connection('second')->maxCod())->toThrow(ApiException::class)
        ->and(sentFor('adeServices_GetMaxCOD'))->toHaveCount(3)
        ->and(GlsConfig::fromArray(['username' => 'u', 'password' => 'p', 'retry' => ['attempts' => 'x', 'sleep' => 50]])->retryPolicy())
        ->toEqual(new RetryPolicy(3, 50));
});

it('classifies transient failures', function (): void {
    $failure = fn(int $status, string $body = ''): RequestException => new RequestException(new Response(new Psr7Response($status, [], $body)));

    expect(RetryPolicy::isTransient(new HttpConnectionException('x')))->toBeTrue()
        ->and(RetryPolicy::isTransient($failure(503)))->toBeTrue()
        ->and(RetryPolicy::isTransient($failure(429)))->toBeTrue()
        ->and(RetryPolicy::isTransient($failure(500, TestCase::fault('err_x'))))->toBeFalse()
        ->and(RetryPolicy::isTransient($failure(404)))->toBeFalse()
        ->and(RetryPolicy::isTransient(new RuntimeException('x')))->toBeFalse();
});

it('logs requests of every connection without sessions or credentials', function (): void {
    $logger = Mockery::mock(Psr\Log\LoggerInterface::class);
    $logger->shouldReceive('log')->times(4)->withArgs(fn(string $level, string $message, array $context): bool => $level === 'info'
        && $message === 'GLS ADE API request'
        && $context['url'] === GlsConfig::ENDPOINT_SANDBOX
        && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'pass')
        && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), GlsFake::SESSION));
    Log::shouldReceive('channel')->with('gls-test')->andReturn($logger);
    config()->set('gls.log.channel', 'gls-test');
    reloadGls();
    Gls::fake();

    expect(Gls::maxCod())->toBe(5000.0)
        ->and(Gls::connection('second')->maxCod())->toBe(5000.0);
});

it('masks credential-like query parameters in logged URLs', function (): void {
    expect(HttpLogger::maskedUrl(GlsConfig::ENDPOINT_SANDBOX . '&session=abc'))->toBe('https://ade-test.gls-poland.com/adeplus/pm1/ade_webapi2.php?wsdl&session=***');
});

it('adds a section to the about command', function (): void {
    Artisan::call('about', ['--only' => 'gls', '--json' => true]);

    $about = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($about['g_l_s'])->toMatchArray([
        'default_connection' => 'default',
        'connections' => 2,
        'environment' => 'sandbox',
        'session_store' => 'memory',
        'log_channel' => 'none',
    ])
        ->and($about['g_l_s']['credentials'])->toContain('CONFIGURED')
        ->and(json_encode($about, JSON_THROW_ON_ERROR))->not->toContain('ade_pass');

    config()->set('gls.connections', []);
    Artisan::call('about', ['--only' => 'gls', '--json' => true]);

    expect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['g_l_s']['credentials'])->toContain('MISSING');
});

it('pings ADE for a connection', function (): void {
    Gls::fake();

    $this->artisan('gls:ping')->expectsOutputToContain('allowed services COD,EXW,ROD,SDS')->assertSuccessful();
    $this->artisan('gls:ping', ['--connection' => 'second'])->expectsOutputToContain('connection "second"')->assertSuccessful();

    Gls::assertSent(fn(Request $request): bool => str_contains($request->body(), 'second_user'));
});

it('reports a failed ping', function (): void {
    fakeAde(['adeLogin' => TestCase::fault('err_user_incorrect_username_password', '', 'adeLogin')]);

    $this->artisan('gls:ping')->expectsOutputToContain('err_user_incorrect_username_password')->assertFailed();
    $this->artisan('gls:ping', ['--connection' => 'missing'])->expectsOutputToContain('missing')->assertFailed();
});

it('fakes the whole shipping flow', function (): void {
    Gls::fake();

    $id = Gls::createConsignment(glsConsignment());

    expect($id)->toBe(GlsFake::CONSIGNMENT_ID)
        ->and(Gls::consignment($id)->parcels[0]->number ?? null)->toBe(GlsFake::PARCEL_NUMBER)
        ->and(Gls::consignmentIds())->toBe([GlsFake::CONSIGNMENT_ID])
        ->and(Gls::labels($id)->content)->toStartWith('%PDF')
        ->and(Gls::parcelLabels($id, 'roll_160x100_pdf'))->toHaveCount(1)
        ->and(Gls::consignmentsLabels([$id])->content)->toStartWith('%PDF')
        ->and(Gls::createPickup([$id]))->toBe(GlsFake::PICKUP_ID)
        ->and(Gls::pickup(GlsFake::PICKUP_ID)->quantity)->toBe(1)
        ->and(Gls::pickupIds())->toBe([GlsFake::PICKUP_ID])
        ->and(Gls::pickupConsignmentIds(GlsFake::PICKUP_ID))->toBe([9001])
        ->and(Gls::pickupConsignmentMap(GlsFake::PICKUP_ID))->toBe([GlsFake::CONSIGNMENT_ID => 9001])
        ->and(Gls::pickupConsignment(9001)->parcels)->toHaveCount(1)
        ->and(Gls::pickupReceipt(GlsFake::PICKUP_ID)->content)->toStartWith('%PDF')
        ->and(Gls::pickupLabels(GlsFake::PICKUP_ID)->content)->toStartWith('%PDF')
        ->and(Gls::pickupConsignmentLabels(9001)->content)->toStartWith('%PDF')
        ->and(Gls::parcelsLabels([GlsFake::PARCEL_NUMBER])->content)->toStartWith('%PDF')
        ->and(Gls::findParcel(GlsFake::PARCEL_NUMBER)->parcels)->toHaveCount(1)
        ->and(Gls::orderCourier(1, '2026-11-05'))->toBeTrue()
        ->and(Gls::allowedServices()->cod)->toBeTrue()
        ->and(Gls::guaranteedServices('30-001')->deliveryBy12)->toBeTrue()
        ->and(Gls::maxCod())->toBe(5000.0)
        ->and(Gls::maxParcelWeights()->national)->toBe(31.5)
        ->and(Gls::shopDeliveryCountries())->toBe(['PL'])
        ->and(Gls::city('30-001'))->toBe('Kraków')
        ->and(Gls::cities('30-001'))->toBe(['Kraków'])
        ->and(Gls::parcelShops('30-001'))->toHaveCount(1)
        ->and(Gls::parcelShop('PL1')?->name)->toBe('Kiosk')
        ->and(Gls::parcelShopsInCountry())->toHaveCount(1)
        ->and(Gls::trackId(GlsFake::PARCEL_NUMBER))->toBe('ZX12AB')
        ->and(Gls::proofOfDelivery(GlsFake::PARCEL_NUMBER)->content)->toStartWith('%PDF')
        ->and(Gls::deleteConsignment($id))->toBe(GlsFake::CONSIGNMENT_ID)
        ->and(Gls::deleteConsignmentByParcel(GlsFake::PARCEL_NUMBER))->toBe(GlsFake::CONSIGNMENT_ID);

    Gls::logout();

    Gls::assertShipmentCreated(fn(string $body): bool => str_contains($body, 'Kowalski'));
    Gls::assertLabelRequested($id);
    Gls::assertPickupOrdered();
    Gls::assertNotSent(fn(Request $request): bool => GlsFake::operation($request) === 'adeLoginIntegrator');
    expect(Gls::recorded())->not->toBeEmpty();
});

it('fakes production and configured endpoints, overrides and unknown operations', function (): void {
    config()->set('gls.sandbox', false);
    config()->set('gls.connections.custom', ['username' => 'custom', 'password' => 'custom_pass', 'endpoint' => 'https://proxy.example.com/ade']);
    reloadGls();
    Gls::fake([
        'adeTrackID_Get' => '<track_id>AB12CD</track_id>',
        'adeZip_GetCity' => fn(Request $request): string => '<city>Gdańsk</city>',
    ]);

    expect(Gls::trackId('1'))->toBe('AB12CD')
        ->and(Gls::city('80-001'))->toBe('Gdańsk')
        ->and(Gls::connection('custom')->maxCod())->toBe(5000.0)
        ->and(fn() => Gls::call('adeProfile_GetIDs'))->toThrow(ApiException::class, 'No fake response for adeProfile_GetIDs');

    Gls::assertSent(fn(Request $request): bool => $request->url() === GlsConfig::ENDPOINT_PRODUCTION);
    Gls::assertSent(fn(Request $request): bool => $request->url() === 'https://proxy.example.com/ade');
    Gls::assertSentCount(6);
});

it('fails assertions when nothing matches', function (): void {
    Gls::fake();
    Gls::assertNothingSent();

    Gls::labels(5);

    expect(fn() => Gls::assertShipmentCreated())->toThrow(AssertionFailedError::class)
        ->and(fn() => Gls::assertLabelRequested(6))->toThrow(AssertionFailedError::class)
        ->and(fn() => Gls::assertPickupOrdered())->toThrow(AssertionFailedError::class);

    Gls::assertLabelRequested(5);
});

it('ignores requests to other services in assertions', function (): void {
    Gls::fake();
    Http::fake(['https://other.test/*' => Http::response([])]);
    Http::get('https://other.test/ping');

    Gls::assertNothingSent();
});
