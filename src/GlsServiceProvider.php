<?php

declare(strict_types=1);

namespace Beziworld\Gls;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the GLS manager and the client of the default connection.
 */
final class GlsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/gls.php', 'gls');

        $this->app->singleton(GlsManager::class, static fn(Application $app): GlsManager => new GlsManager(
            $app->make(HttpFactory::class),
            $app->make(Config::class),
            $app->bound(CacheFactory::class) ? $app->make(CacheFactory::class) : null,
        ));

        $this->app->bind(GlsClient::class, static fn(Application $app): GlsClient => $app->make(GlsManager::class)->connection());
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/gls.php' => $this->app->configPath('gls.php')], 'gls-config');
        }
    }
}
