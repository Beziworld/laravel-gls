<?php

declare(strict_types=1);

namespace Beziworld\Gls;

use Beziworld\Gls\Console\PingCommand;
use Composer\InstalledVersions;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * Registers the GLS manager, the client of the default connection, the console command and the "about" section.
 */
final class GlsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/gls.php', 'gls');

        $this->app->singleton(GlsManager::class, static function (Application $app): GlsManager {
            $config = $app->make(Config::class);
            $channel = $config->get('gls.log.channel');
            $logger = is_string($channel) && trim($channel) !== '' ? $app->make('log')->channel(trim($channel)) : null;

            return new GlsManager(
                $app->make(HttpFactory::class),
                $config,
                $app->bound(CacheFactory::class) ? $app->make(CacheFactory::class) : null,
                $logger instanceof LoggerInterface ? $logger : null,
            );
        });

        $this->app->bind(GlsClient::class, static fn(Application $app): GlsClient => $app->make(GlsManager::class)->connection());
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/gls.php' => $this->app->configPath('gls.php')], 'gls-config');
            $this->commands([PingCommand::class]);
            $this->registerAboutSection();
        }
    }

    /**
     * Adds a "GLS" section to "php artisan about" without revealing any credential.
     */
    private function registerAboutSection(): void
    {
        if (! class_exists(AboutCommand::class)) {
            return;
        }

        AboutCommand::add('GLS', function (): array {
            $config = $this->app->make(Config::class);
            $connections = $config->get('gls.connections');
            $connections = is_array($connections) ? $connections : [];
            $default = is_string($default = $config->get('gls.default')) && $default !== '' ? $default : 'default';
            $credentials = is_array($connections[$default] ?? null) ? $connections[$default] : $config->get('gls', []);
            $configured = static fn(string $key): bool => is_array($credentials) && is_scalar($value = $credentials[$key] ?? null) && trim((string) $value) !== '';

            return [
                'Version' => InstalledVersions::isInstalled('beziworld/laravel-gls')
                    ? (string) InstalledVersions::getPrettyVersion('beziworld/laravel-gls')
                    : 'unknown',
                'Default connection' => $default,
                'Connections' => count($connections),
                'Environment' => filter_var($config->get('gls.sandbox', false), FILTER_VALIDATE_BOOL) ? 'sandbox' : 'production',
                'Credentials' => $configured('username') && $configured('password')
                    ? '<fg=green;options=bold>CONFIGURED</>'
                    : '<fg=yellow;options=bold>MISSING</>',
                'Session store' => is_string($store = $config->get('gls.session_store')) && $store !== '' ? $store : 'memory',
                'Log channel' => is_string($channel = $config->get('gls.log.channel')) && $channel !== '' ? $channel : 'none',
            ];
        });
    }
}
