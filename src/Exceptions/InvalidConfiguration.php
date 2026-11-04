<?php

declare(strict_types=1);

namespace Beziworld\Gls\Exceptions;

/**
 * Raised when the package configuration is incomplete or invalid.
 */
final class InvalidConfiguration extends GlsException
{
    public static function missing(string $key, string $env): self
    {
        return new self(sprintf('GLS "%s" is not configured. Set %s in the environment.', $key, $env));
    }

    public static function unknownConnection(string $name): self
    {
        return new self(sprintf('GLS connection "%s" is not defined in config/gls.php (connections).', $name));
    }
}
