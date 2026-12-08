<?php

declare(strict_types=1);

namespace Beziworld\Gls;

use Beziworld\Gls\Exceptions\InvalidConfiguration;
use Beziworld\Gls\Support\RetryPolicy;

/**
 * Validated, immutable configuration of one GLS ADE account.
 */
final readonly class GlsConfig
{
    public const string ENDPOINT_PRODUCTION = 'https://adeplus.gls-poland.com/adeplus/pm1/ade_webapi2.php?wsdl';

    public const string ENDPOINT_SANDBOX = 'https://ade-test.gls-poland.com/adeplus/pm1/ade_webapi2.php?wsdl';

    public const string DEFAULT_LABEL_MODE = 'roll_160x100_pdf';

    public const string DEFAULT_RECEIPT_MODE = 'condensed';

    /**
     * Sessions expire 30 minutes after the last call; a cached session is reused for a shorter time.
     */
    public const int DEFAULT_SESSION_TTL = 1500;

    public function __construct(
        public string $username,
        #[\SensitiveParameter]
        public string $password,
        public bool $sandbox = false,
        public ?string $integrator = null,
        public ?string $endpointOverride = null,
        public int $timeout = 30,
        public string $labelMode = self::DEFAULT_LABEL_MODE,
        public string $receiptMode = self::DEFAULT_RECEIPT_MODE,
        public ?string $sessionStore = null,
        public int $sessionTtl = self::DEFAULT_SESSION_TTL,
        public string $timezone = 'Europe/Warsaw',
        public string $name = 'default',
        public int $retryAttempts = 3,
        public int $retrySleep = 200,
    ) {}

    /**
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config, string $name = 'default'): self
    {
        $string = static fn(string $key): ?string => is_scalar($config[$key] ?? null) && trim((string) $config[$key]) !== '' ? trim((string) $config[$key]) : null;
        $positive = static fn(string $key, int $default): int => is_numeric($config[$key] ?? null) && (int) $config[$key] > 0 ? (int) $config[$key] : $default;

        return new self(
            username: $string('username') ?? throw InvalidConfiguration::missing('username', 'GLS_USERNAME'),
            password: is_scalar($config['password'] ?? null) && (string) $config['password'] !== '' ? (string) $config['password'] : throw InvalidConfiguration::missing('password', 'GLS_PASSWORD'),
            sandbox: filter_var($config['sandbox'] ?? false, FILTER_VALIDATE_BOOL),
            integrator: $string('integrator'),
            endpointOverride: $string('endpoint'),
            timeout: $positive('timeout', 30),
            labelMode: $string('label_mode') ?? self::DEFAULT_LABEL_MODE,
            receiptMode: $string('receipt_mode') ?? self::DEFAULT_RECEIPT_MODE,
            sessionStore: $string('session_store'),
            sessionTtl: $positive('session_ttl', self::DEFAULT_SESSION_TTL),
            timezone: $string('timezone') ?? 'Europe/Warsaw',
            name: $name,
            retryAttempts: self::positiveInt(data_get($config, 'retry.attempts'), 3),
            retrySleep: self::positiveInt(data_get($config, 'retry.sleep'), 200),
        );
    }

    /**
     * Address the SOAP requests are posted to: the service location from the WSDL unless overridden.
     */
    public function endpoint(): string
    {
        return $this->endpointOverride ?? $this->namespace();
    }

    /**
     * Target namespace of the WSDL, which ADE sets to the WSDL address of the environment.
     */
    public function namespace(): string
    {
        return $this->sandbox ? self::ENDPOINT_SANDBOX : self::ENDPOINT_PRODUCTION;
    }

    public function retryPolicy(): RetryPolicy
    {
        return new RetryPolicy($this->retryAttempts, $this->retrySleep);
    }

    /**
     * Cache key of the session identifier, unique per endpoint and account.
     */
    public function sessionKey(): string
    {
        return 'gls:session:' . hash('sha256', $this->endpoint() . '|' . $this->username . '|' . ($this->integrator ?? ''));
    }

    private static function positiveInt(mixed $value, int $default): int
    {
        return is_numeric($value) && (int) $value >= 1 ? (int) $value : $default;
    }
}
