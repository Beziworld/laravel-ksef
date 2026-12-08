<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * Retry rules for transient failures.
 *
 * A request is repeated only after a connection error or a 5xx response, with
 * an exponential delay. HTTP 429 is not repeated: KSeF counts its limits per
 * second, minute and hour and returns Retry-After, so an immediate repeat
 * would only consume the quota; the caller receives an ApiException with the
 * Retry-After value instead. Callers apply the policy only to requests that
 * are safe to repeat.
 */
final readonly class RetryPolicy
{
    /**
     * @param int $attempts Total number of attempts, 1 disables retrying.
     * @param int $sleepMilliseconds Delay before the first retry, doubled for every next one.
     */
    public function __construct(
        public int $attempts = 3,
        public int $sleepMilliseconds = 200,
    ) {}

    public function apply(PendingRequest $request): PendingRequest
    {
        if ($this->attempts <= 1) {
            return $request;
        }

        return $request->retry(
            $this->attempts,
            $this->delay(...),
            static fn(Throwable $exception): bool => self::isTransient($exception),
            throw: false,
        );
    }

    public static function isTransient(Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        if ($exception instanceof RequestException) {
            return $exception->response->status() >= 500;
        }

        return false;
    }

    private function delay(int $attempt): int
    {
        return $this->sleepMilliseconds * (2 ** max(0, $attempt - 1));
    }
}
