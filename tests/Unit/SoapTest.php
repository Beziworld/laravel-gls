<?php

declare(strict_types=1);

use Beziworld\Gls\Support\Soap;
use Beziworld\Gls\Tests\TestCase;

it('qualifies every element with the service namespace', function (): void {
    $xml = Soap::envelope(TestCase::ENDPOINT, 'adeLogin', ['user_name' => 'jan', 'user_password' => 'p&ss<1>']);
    $dom = new DOMDocument();
    $dom->loadXML($xml);
    $xpath = new DOMXPath($dom);
    $xpath->registerNamespace('ns1', TestCase::ENDPOINT);

    expect($xpath->evaluate('string(/*/*/ns1:adeLogin/ns1:user_name)'))->toBe('jan')
        ->and($xpath->evaluate('string(/*/*/ns1:adeLogin/ns1:user_password)'))->toBe('p&ss<1>')
        ->and($xpath->evaluate('count(/*/*/ns1:adeLogin/user_name)'))->toBe(0.0);
});

it('serializes lists as repeated elements, booleans as words and skips nulls', function (): void {
    $xml = Soap::envelope(TestCase::ENDPOINT, 'adePickup_Create', [
        'consigns_ids' => ['items' => [3, 2, 1]],
        'desc' => null,
        'flag' => true,
        'off' => false,
        'weight' => 2.50,
    ]);

    expect($xml)->toContain('<ns1:items>3</ns1:items><ns1:items>2</ns1:items><ns1:items>1</ns1:items>')
        ->toContain('<ns1:flag>true</ns1:flag>')
        ->toContain('<ns1:off>false</ns1:off>')
        ->toContain('<ns1:weight>2.5</ns1:weight>')
        ->not->toContain('desc');
});

it('parses the response element into arrays keyed by local names', function (): void {
    $parsed = Soap::parse(TestCase::returning('adePreparingBox_GetConsignIDs', '<items>12</items><items>11</items>'));

    expect($parsed['fault'])->toBeNull()
        ->and(Soap::strings($parsed['body']['return']))->toBe(['12', '11']);
});

it('normalizes a single element and a list of elements to a list', function (): void {
    expect(Soap::items(['items' => ['a' => '1']]))->toBe([['a' => '1']])
        ->and(Soap::items(['items' => [['a' => '1'], ['a' => '2']]]))->toHaveCount(2)
        ->and(Soap::items('text'))->toBe([])
        ->and(Soap::strings(['items' => '5']))->toBe(['5'])
        ->and(Soap::strings(null))->toBe([]);
});

it('reads the ADE fault code, message, actor and detail', function (): void {
    $parsed = Soap::parse(TestCase::fault('err_cons_weight_of_parcel_is_to_large', 'weight: 40', 'adePreparingBox_Insert', '31.5'));

    expect($parsed['fault'])->toBe([
        'code' => 'err_cons_weight_of_parcel_is_to_large',
        'message' => 'weight: 40',
        'actor' => 'adePreparingBox_Insert',
        'detail' => '31.5',
    ]);
});

it('strips the namespace prefix of standard fault codes', function (): void {
    $parsed = Soap::parse(TestCase::fault('SOAP-ENV:Server', 'Internal error'));

    expect($parsed['fault']['code'] ?? null)->toBe('Server');
});

it('reports invalid XML and empty bodies as client faults', function (): void {
    expect(Soap::parse('<html>Service Unavailable')['fault']['code'] ?? null)->toBe('Client')
        ->and(Soap::parse('')['fault']['message'] ?? null)->toBe('The response is not valid XML.')
        ->and(Soap::parse(TestCase::soap(''))['fault']['message'] ?? null)->toBe('The response has no SOAP body.');
});

it('parses the fault envelope returned by the ADE test environment', function (): void {
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/"><SOAP-ENV:Body><SOAP-ENV:Fault>'
        . '<faultcode>err_sess_not_found</faultcode><faultstring>country: PL zip: 00-001</faultstring>'
        . '<faultactor>adeZip_GetCity</faultactor><detail></detail></SOAP-ENV:Fault></SOAP-ENV:Body></SOAP-ENV:Envelope>';

    expect(Soap::parse($xml)['fault'])->toBe([
        'code' => 'err_sess_not_found',
        'message' => 'country: PL zip: 00-001',
        'actor' => 'adeZip_GetCity',
        'detail' => null,
    ]);
});
