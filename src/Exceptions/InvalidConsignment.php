<?php

declare(strict_types=1);

namespace Beziworld\Gls\Exceptions;

/**
 * Raised before any request is sent when consignment data cannot be valid for ADE.
 */
final class InvalidConsignment extends GlsException
{
    public static function because(string $reason): self
    {
        return new self('Invalid GLS consignment: ' . $reason);
    }
}
