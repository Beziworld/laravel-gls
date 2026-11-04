<?php

declare(strict_types=1);

namespace Beziworld\Gls\Exceptions;

/**
 * Raised when ADE rejects the login: wrong credentials, a blocked account or missing WebAPI access.
 */
final class AuthenticationException extends ApiException {}
