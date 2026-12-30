<?php

declare(strict_types=1);

namespace QueMailer;

use Exception;

/**
 * Thrown for every QueMailer API and transport failure.
 *
 * getCode() carries the HTTP status (0 for a network/timeout failure).
 * The API key is never stored on or exposed by this exception.
 */
final class QueMailerException extends Exception
{
    /** HTTP status code, or 0 for a network/timeout failure. */
    private int $statusCode;

    /** Machine-readable error type, e.g. "validation_error". */
    private string $errorType;

    /** @var array<string,mixed> Field-level errors, when the API returns them. */
    private array $errors;

    /** Request id echoed by the API (X-Request-Id), for support. */
    private ?string $requestId;

    /** Seconds to wait before retrying, from a 429 Retry-After header. */
    private ?int $retryAfter;

    /**
     * @param array<string,mixed> $errors
     */
    public function __construct(
        string $message,
        int $statusCode = 0,
        string $errorType = 'network_error',
        array $errors = [],
        ?string $requestId = null,
        ?int $retryAfter = null
    ) {
        parent::__construct($message, $statusCode);
        $this->statusCode = $statusCode;
        $this->errorType = $errorType;
        $this->errors = $errors;
        $this->requestId = $requestId;
        $this->retryAfter = $retryAfter;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getErrorType(): string
    {
        return $this->errorType;
    }

    /** @return array<string,mixed> */
    public function getErrors(): array
    {
        return $this->errors;
    }

    public function getRequestId(): ?string
    {
        return $this->requestId;
    }

    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }

    public function isValidationError(): bool
    {
        return $this->statusCode === 422 || $this->statusCode === 400;
    }

    public function isAuthenticationError(): bool
    {
        return $this->statusCode === 401 || $this->statusCode === 403;
    }

    public function isRateLimitError(): bool
    {
        return $this->statusCode === 429;
    }
}
