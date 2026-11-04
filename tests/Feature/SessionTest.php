<?php

declare(strict_types=1);

use Beziworld\Gls\Data\Address;
use Beziworld\Gls\Data\Consignment;
use Beziworld\Gls\Exceptions\ApiException;
use Beziworld\Gls\Exceptions\AuthenticationException;
use Beziworld\Gls\Exceptions\ConnectionException;
use Beziworld\Gls\Facades\Gls;
use Beziworld\Gls\GlsClient;
use Beziworld\Gls\GlsManager;
use Beziworld\Gls\Tests\TestCase;
use Illuminate\Http\Client\ConnectionException as HttpConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function parcel(): Consignment
{
    return Consignment::to(new Address('Anna Kowalska', '30-001', 'Kraków', 'Długa 5'))->withParcel(1.5);
}

it('logs in once and reuses the session for later calls', function (): void {
    fakeAde(['adeServices_GetMaxCOD' => TestCase::returning('adeServices_GetMaxCOD', '<max_cod>5000.00</max_cod>')]);

    expect(Gls::maxCod())->toBe(5000.0)
        ->and(Gls::maxCod())->toBe(5000.0)
        ->and(sentFor('adeLogin'))->toHaveCount(1);

    $login = sentFor('adeLogin')[0];

    expect(sentText($login, 'ns1:user_name'))->toBe('ade_user')
        ->and(sentText($login, 'ns1:user_password'))->toBe('ade_pass')
        ->and($login->url())->toBe(TestCase::ENDPOINT)
        ->and($login->header('SOAPAction')[0])->toBe('"' . TestCase::ENDPOINT . '#adeLogin"')
        ->and($login->header('Content-Type')[0])->toStartWith('text/xml');

    foreach (sentFor('adeServices_GetMaxCOD') as $call) {
        expect(sentText($call, 'ns1:session'))->toBe('SESSION-1');
    }
});

it('uses adeLoginIntegrator when an integrator key is configured', function (): void {
    fakeAde(['adeLoginIntegrator' => TestCase::returning('adeLoginIntegrator', '<session>SESSION-I</session>')]);

    $client = Gls::using(['username' => 'u', 'password' => 'p', 'integrator' => 'INT-KEY']);

    expect($client->login())->toBe('SESSION-I');

    Http::assertSent(fn(Request $request): bool => adeOperation($request) === 'adeLoginIntegrator'
        && sentText($request, 'ns1:integrator') === 'INT-KEY');
});

it('logs in again and repeats the call once when the session has expired', function (): void {
    fakeAde([
        'adeLogin' => [TestCase::returning('adeLogin', '<session>OLD</session>'), TestCase::returning('adeLogin', '<session>NEW</session>')],
        'adePreparingBox_Insert' => [TestCase::fault('err_sess_expired', '', 'adePreparingBox_Insert'), TestCase::returning('adePreparingBox_Insert', '<id>501</id>')],
    ]);

    expect(Gls::createConsignment(parcel()))->toBe(501);

    $inserts = sentFor('adePreparingBox_Insert');

    expect($inserts)->toHaveCount(2)
        ->and(sentText($inserts[0], 'ns1:session'))->toBe('OLD')
        ->and(sentText($inserts[1], 'ns1:session'))->toBe('NEW')
        ->and(sentFor('adeLogin'))->toHaveCount(2);
});

it('gives up when the session is rejected again after a new login', function (): void {
    fakeAde(['adePickup_Get' => TestCase::fault('err_sess_not_found', '', 'adePickup_Get')]);

    expect(fn(): mixed => Gls::pickup(1))->toThrow(ApiException::class, 'err_sess_not_found')
        ->and(sentFor('adePickup_Get'))->toHaveCount(2);
});

it('never repeats a write after a connection error', function (): void {
    fakeAde(['adePreparingBox_Insert' => Http::failedConnection('timed out')]);

    try {
        Gls::createConsignment(parcel());
        $this->fail('The connection error was not reported.');
    } catch (ConnectionException $exception) {
        expect($exception->getPrevious())->toBeInstanceOf(HttpConnectionException::class)
            ->and($exception->getMessage())->toContain('adePreparingBox_Insert');
    }

    expect(sentFor('adePreparingBox_Insert'))->toHaveCount(1);
});

it('reports rejected credentials as an authentication error', function (): void {
    fakeAde(['adeLogin' => TestCase::fault('err_user_incorrect_username_password', '', 'adeLogin')]);

    try {
        Gls::login();
        $this->fail('The rejected login was not reported.');
    } catch (AuthenticationException $exception) {
        expect($exception->errorCode())->toBe('err_user_incorrect_username_password')
            ->and($exception->operation())->toBe('adeLogin')
            ->and($exception->httpStatus())->toBe(500);
    }
});

it('logs out and starts a new session on the next call', function (): void {
    fakeAde([
        'adeLogin' => [TestCase::returning('adeLogin', '<session>FIRST</session>'), TestCase::returning('adeLogin', '<session>SECOND</session>')],
        'adeLogout' => TestCase::returning('adeLogout', '<session>FIRST</session>'),
    ]);

    expect(Gls::sessionId())->toBe('FIRST');

    Gls::logout();

    expect(sentText(sentFor('adeLogout')[0], 'ns1:session'))->toBe('FIRST')
        ->and(Gls::sessionId())->toBe('SECOND');
});

it('ignores an expired session on logout and does nothing without a session', function (): void {
    fakeAde(['adeLogout' => TestCase::fault('err_sess_expired', '', 'adeLogout')]);

    Gls::logout();
    Gls::sessionId();
    Gls::logout();

    expect(sentFor('adeLogout'))->toHaveCount(1);
});

it('shares the session through a configured cache store', function (): void {
    config()->set('gls.session_store', 'array');
    fakeAde();

    $first = Gls::using(['username' => 'shared', 'password' => 'p']);
    $second = Gls::using(['username' => 'shared', 'password' => 'p']);

    expect($first->sessionId())->toBe('SESSION-1')
        ->and($second->sessionId())->toBe('SESSION-1')
        ->and(sentFor('adeLogin'))->toHaveCount(1)
        ->and(cache()->store('array')->get($first->config()->sessionKey()))->toBe('SESSION-1');
});

it('keeps the session in memory only by default', function (): void {
    fakeAde();

    $first = Gls::using(['username' => 'shared', 'password' => 'p']);
    $first->sessionId();
    Gls::using(['username' => 'shared', 'password' => 'p'])->sessionId();

    expect(sentFor('adeLogin'))->toHaveCount(2)
        ->and(cache()->store('array')->get($first->config()->sessionKey()))->toBeNull();
});

it('resolves named connections and runtime credentials', function (): void {
    fakeAde();

    Gls::connection('second')->login();
    Gls::using(['username' => 'tenant', 'password' => 'secret'])->login();

    $logins = sentFor('adeLogin');

    expect(sentText($logins[0], 'ns1:user_name'))->toBe('second_user')
        ->and(sentText($logins[1], 'ns1:user_name'))->toBe('tenant')
        ->and(Gls::connection('second'))->toBe(Gls::connection('second'))
        ->and(Gls::connectionNames())->toBe(['default', 'second'])
        ->and(app(GlsClient::class)->config()->username)->toBe('ade_user')
        ->and(app(GlsManager::class)->getDefaultConnection())->toBe('default');
});

it('fails clearly for an unknown connection', function (): void {
    Gls::connection('missing');
})->throws(Beziworld\Gls\Exceptions\InvalidConfiguration::class, 'connection "missing"');

it('supports single-account configuration without connections', function (): void {
    config()->set('gls.connections', []);
    config()->set('gls.username', 'flat_user');
    config()->set('gls.password', 'flat_pass');
    fakeAde();

    Gls::purge();
    Gls::login();

    expect(sentText(sentFor('adeLogin')[0], 'ns1:user_name'))->toBe('flat_user');
});
