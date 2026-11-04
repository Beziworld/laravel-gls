<?php

declare(strict_types=1);

namespace Beziworld\Gls\Exceptions;

/**
 * Raised when ADE WebAPI returns a SOAP fault or an unexpected HTTP response.
 *
 * ADE reports every error as a SOAP fault whose faultcode is a stable error
 * code (errorCode(), for example "err_cons_not_found"), whose faultstring
 * carries additional information such as the rejected identifier
 * (faultString()) and whose detail element holds values like the maximum
 * parcel weight for some errors (detail()).
 */
class ApiException extends GlsException
{
    /**
     * Error codes that mean the session identifier is no longer valid.
     */
    public const array SESSION_ERRORS = ['err_sess_not_found', 'err_sess_expired'];

    /**
     * Error codes returned by the login methods for rejected credentials or accounts.
     */
    public const array AUTHENTICATION_ERRORS = [
        'err_user_incorrect_username_password',
        'err_user_permissions_problem',
        'err_user_blocked',
        'err_user_webapi_blocked',
        'err_user_login_by_localization_code_required',
        'err_sess_create_problem',
    ];

    final public function __construct(
        string $message,
        ?string $errorCode,
        private readonly string $operation,
        private readonly ?string $faultString = null,
        private readonly ?string $detail = null,
        private readonly ?int $httpStatus = null,
    ) {
        parent::__construct($message, $errorCode, $httpStatus ?? 0);
    }

    /**
     * Creates the exception matching the error code: AuthenticationException for rejected credentials.
     */
    public static function fault(string $operation, string $errorCode, string $faultString, ?string $detail = null, ?int $httpStatus = null): self
    {
        $class = in_array($errorCode, self::AUTHENTICATION_ERRORS, true) ? AuthenticationException::class : self::class;
        $message = sprintf('GLS %s failed: %s', $operation, $errorCode);

        if ($faultString !== '' && $faultString !== $errorCode) {
            $message .= ' (' . $faultString . ')';
        }

        return new $class($message, $errorCode, $operation, $faultString !== '' ? $faultString : null, $detail, $httpStatus);
    }

    /**
     * Unsuccessful HTTP response without a SOAP fault.
     */
    public static function http(string $operation, int $status): self
    {
        return new self(sprintf('GLS %s failed: HTTP status %d', $operation, $status), null, $operation, null, null, $status);
    }

    /**
     * Successful response that lacks an expected element.
     */
    public static function unexpected(string $operation, string $missing): self
    {
        return new self(sprintf('GLS %s returned an unexpected response: %s is missing.', $operation, $missing), null, $operation);
    }

    public function operation(): string
    {
        return $this->operation;
    }

    public function faultString(): ?string
    {
        return $this->faultString;
    }

    public function detail(): ?string
    {
        return $this->detail;
    }

    public function httpStatus(): ?int
    {
        return $this->httpStatus;
    }

    public function isSessionError(): bool
    {
        return in_array($this->errorCode(), self::SESSION_ERRORS, true);
    }

    public function isNotFound(): bool
    {
        $code = $this->errorCode() ?? '';

        return str_ends_with($code, '_not_found') && ! $this->isSessionError();
    }
}
