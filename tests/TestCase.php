<?php

declare(strict_types=1);

namespace Beziworld\Gls\Tests;

use Beziworld\Gls\GlsConfig;
use Beziworld\Gls\GlsServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    public const string ENDPOINT = GlsConfig::ENDPOINT_SANDBOX;

    protected function getPackageProviders($app): array
    {
        return [GlsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('gls.sandbox', true);
        $app['config']->set('gls.connections', [
            'default' => ['username' => 'ade_user', 'password' => 'ade_pass', 'integrator' => null],
            'second' => ['username' => 'second_user', 'password' => 'second_pass'],
        ]);
    }

    /**
     * Wraps a body in a SOAP envelope, as ADE does.
     */
    public static function soap(string $body): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ns1="' . htmlspecialchars(self::ENDPOINT) . '"><SOAP-ENV:Body>' . $body . '</SOAP-ENV:Body></SOAP-ENV:Envelope>';
    }

    /**
     * Successful response of an operation with the given content of the "return" element.
     */
    public static function returning(string $operation, string $return): string
    {
        return self::soap('<ns1:' . $operation . 'Response><ns1:return>' . $return . '</ns1:return></ns1:' . $operation . 'Response>');
    }

    /**
     * SOAP fault in the ADE format: the error code in faultcode, extra information in faultstring.
     */
    public static function fault(string $code, string $message = '', string $actor = 'adeLogin', ?string $detail = null): string
    {
        return self::soap('<SOAP-ENV:Fault><faultcode>' . $code . '</faultcode><faultstring>' . $message . '</faultstring><faultactor>' . $actor . '</faultactor>' . ($detail !== null ? '<detail>' . $detail . '</detail>' : '') . '</SOAP-ENV:Fault>');
    }
}
