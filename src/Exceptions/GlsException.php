<?php

declare(strict_types=1);

namespace Beziworld\Gls\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Base exception for every error raised by the GLS integration.
 *
 * errorCode() returns the ADE error code (for example
 * "err_cons_receiver_zipcode_is_invalid") when the error originates from
 * the API, and null for local errors.
 */
class GlsException extends RuntimeException
{
    public function __construct(
        string $message = '',
        private readonly ?string $errorCode = null,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function errorCode(): ?string
    {
        return $this->errorCode;
    }
}
