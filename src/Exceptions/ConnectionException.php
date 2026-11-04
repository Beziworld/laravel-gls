<?php

declare(strict_types=1);

namespace Beziworld\Gls\Exceptions;

use Throwable;

/**
 * Raised when ADE WebAPI cannot be reached.
 *
 * Calls are never repeated after a transport error, because the request
 * may have been processed: repeating adePreparingBox_Insert or
 * adePickup_Create could create duplicates.
 */
final class ConnectionException extends GlsException
{
    public static function during(string $operation, Throwable $previous): self
    {
        return new self(sprintf('Could not connect to GLS ADE WebAPI (%s): %s', $operation, $previous->getMessage()), null, 0, $previous);
    }
}
