<?php

declare(strict_types=1);

namespace Beziworld\Gls;

use Beziworld\Gls\Exceptions\InvalidConfiguration;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Client\Factory as HttpFactory;
use Psr\Log\LoggerInterface;

/**
 * Resolves GLS clients for any number of ADE accounts.
 *
 * Named connections (each with its own login, password and optional
 * integrator key) are defined in config/gls.php, in the same way as
 * database connections; options outside "connections" are shared defaults.
 * Clients for credentials stored at runtime (for example per tenant in the
 * database) are created with using(). Calls made directly on the manager
 * go to the default connection.
 *
 * @mixin GlsClient
 */
final class GlsManager
{
    /** @var array<string, GlsClient> */
    private array $clients = [];

    public function __construct(
        private readonly HttpFactory $http,
        private readonly Config $config,
        private readonly ?CacheFactory $cache = null,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    /**
     * Client of a configured connection; the default connection when no name is given.
     *
     * @throws InvalidConfiguration When the connection is not defined or incomplete.
     */
    public function connection(?string $name = null): GlsClient
    {
        $name ??= $this->getDefaultConnection();

        return $this->clients[$name] ??= new GlsClient($this->http, $this->configFor($name), $this->cache, $this->logger);
    }

    /**
     * Client for credentials provided at runtime, merged with the shared options.
     *
     * @param GlsConfig|array<string, mixed> $config Keys as in a connection: username, password, integrator, sandbox, ...
     */
    public function using(GlsConfig|array $config): GlsClient
    {
        return new GlsClient(
            $this->http,
            $config instanceof GlsConfig ? $config : GlsConfig::fromArray(self::merge($this->shared(), $config), 'runtime'),
            $this->cache,
            $this->logger,
        );
    }

    public function getDefaultConnection(): string
    {
        $default = $this->config->get('gls.default');

        return is_string($default) && $default !== '' ? $default : 'default';
    }

    /**
     * Names of the configured connections.
     *
     * @return list<string>
     */
    public function connectionNames(): array
    {
        $connections = $this->config->get('gls.connections');

        if (! is_array($connections) || $connections === []) {
            return [$this->getDefaultConnection()];
        }

        return array_map(strval(...), array_keys($connections));
    }

    /**
     * Logs out of every resolved connection.
     */
    public function logoutAll(): void
    {
        foreach ($this->clients as $client) {
            $client->logout();
        }
    }

    /**
     * Forgets resolved clients, for example after the configuration changed.
     */
    public function purge(?string $name = null): void
    {
        if ($name === null) {
            $this->clients = [];

            return;
        }

        unset($this->clients[$name]);
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        $callable = [$this->connection(), $method];

        if (! is_callable($callable)) {
            throw new \BadMethodCallException(sprintf('Method %s::%s does not exist.', GlsClient::class, $method));
        }

        return $callable(...$arguments);
    }

    private function configFor(string $name): GlsConfig
    {
        $connections = $this->config->get('gls.connections');

        if (! is_array($connections) || $connections === []) {
            // Single-account configuration with credentials at the top level.
            if ($name !== $this->getDefaultConnection()) {
                throw InvalidConfiguration::unknownConnection($name);
            }

            return GlsConfig::fromArray($this->shared(), $name);
        }

        $connection = $connections[$name] ?? null;

        if (! is_array($connection)) {
            throw InvalidConfiguration::unknownConnection($name);
        }

        return GlsConfig::fromArray(self::merge($this->shared(), $connection), $name);
    }

    /**
     * Applies connection options over the shared ones; empty values (unset environment variables) do not override.
     *
     * @param array<string, mixed> $shared
     * @param array<array-key, mixed> $connection
     * @return array<string, mixed>
     */
    private static function merge(array $shared, array $connection): array
    {
        foreach ($connection as $key => $item) {
            if ($item !== null && $item !== '') {
                $shared[(string) $key] = $item;
            }
        }

        return $shared;
    }

    /**
     * Options shared by every connection: everything outside "default" and "connections".
     *
     * @return array<string, mixed>
     */
    private function shared(): array
    {
        $config = $this->config->get('gls', []);
        $config = is_array($config) ? $config : [];
        unset($config['default'], $config['connections']);

        /** @var array<string, mixed> $config */
        return $config;
    }
}
