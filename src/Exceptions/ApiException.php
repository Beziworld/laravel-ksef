<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Exceptions;

use Throwable;

/**
 * Raised when KSeF rejects a request or cannot be reached.
 *
 * exceptionCode() returns the KSeF exception code; retryAfter() the number
 * of seconds to wait after HTTP 429.
 */
final class ApiException extends KsefException
{
    public function __construct(
        string $message,
        private readonly ?int $httpStatus = null,
        private readonly ?int $exceptionCode = null,
        private readonly ?int $retryAfter = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $httpStatus ?? 0, $previous);
    }

    /**
     * Parses both the legacy {"exception": {...}} body and problem+json responses.
     *
     * @param array<array-key, mixed> $payload
     */
    public static function fromResponse(array $payload, int $httpStatus, ?int $retryAfter = null): self
    {
        $exception = is_array($payload['exception'] ?? null) ? $payload['exception'] : [];
        $details = is_array($exception['exceptionDetailList'] ?? null) ? $exception['exceptionDetailList'] : [];
        $first = is_array($details[0] ?? null) ? $details[0] : [];

        $code = is_numeric($first['exceptionCode'] ?? null) ? (int) $first['exceptionCode'] : null;
        $description = $first['exceptionDescription'] ?? $payload['detail'] ?? $payload['title'] ?? null;
        $extra = is_array($first['details'] ?? null) ? implode('; ', array_filter($first['details'], is_string(...))) : '';

        $message = sprintf(
            'KSeF error%s: %s%s',
            $code !== null ? ' ' . $code : '',
            is_string($description) && $description !== '' ? $description : sprintf('request failed with HTTP status %d', $httpStatus),
            $extra !== '' ? ' (' . $extra . ')' : '',
        );

        return new self($message, $httpStatus, $code, $retryAfter);
    }

    public static function transport(Throwable $previous): self
    {
        return new self('Could not connect to KSeF: ' . $previous->getMessage(), previous: $previous);
    }

    public static function timeout(string $what): self
    {
        return new self(sprintf('KSeF is still processing %s; check its status later.', $what));
    }

    public function httpStatus(): ?int
    {
        return $this->httpStatus;
    }

    public function exceptionCode(): ?int
    {
        return $this->exceptionCode;
    }

    public function retryAfter(): ?int
    {
        return $this->retryAfter;
    }

    public function isRateLimited(): bool
    {
        return $this->httpStatus === 429;
    }
}
