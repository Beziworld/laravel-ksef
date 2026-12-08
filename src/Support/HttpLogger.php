<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Support;

use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Guzzle middleware that writes one log entry per HTTP attempt.
 *
 * Only the method, the URL, the response status and the duration are logged.
 * Request and response bodies and headers are never written, and the values of
 * query parameters whose names suggest a credential are replaced with a mask,
 * so the log channel never receives keys, tokens or personal data.
 */
final class HttpLogger
{
    private const string MASK = '***';

    private const string SENSITIVE_PARAMETER = '/key|token|secret|pass|sig|auth|login|hash|sid|session/i';

    /**
     * @return Closure(callable(RequestInterface, array<string, mixed>): PromiseInterface): (Closure(RequestInterface, array<string, mixed>): PromiseInterface)
     */
    public static function middleware(LoggerInterface $logger, string $service): Closure
    {
        return static fn(callable $handler): Closure => static function (RequestInterface $request, array $options) use ($handler, $logger, $service): PromiseInterface {
            $started = hrtime(true);
            $context = static fn(array $extra): array => [
                'method' => $request->getMethod(),
                'url' => self::maskedUrl($request->getUri()),
                'duration_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
            ] + $extra;

            /** @var PromiseInterface $promise */
            $promise = $handler($request, $options);

            return $promise->then(
                static function (ResponseInterface $response) use ($logger, $service, $context): ResponseInterface {
                    $status = $response->getStatusCode();
                    $level = $status >= 500 ? 'error' : ($status >= 400 ? 'warning' : 'info');
                    $logger->log($level, sprintf('%s API request', $service), $context(['status' => $status]));

                    return $response;
                },
                static function (mixed $reason) use ($logger, $service, $context): PromiseInterface {
                    $logger->error(sprintf('%s API request failed', $service), $context([
                        'error' => $reason instanceof Throwable ? $reason->getMessage() : 'unknown error',
                    ]));

                    return Create::rejectionFor($reason);
                },
            );
        };
    }

    /**
     * Returns the URL without user info and with credential-like query values masked.
     */
    public static function maskedUrl(UriInterface|string $uri): string
    {
        $uri = (string) $uri;
        $parts = parse_url($uri);

        if ($parts === false) {
            return self::MASK;
        }

        $url = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . ($parts['path'] ?? '');

        if (! isset($parts['query']) || $parts['query'] === '') {
            return $url;
        }

        $pairs = [];

        foreach (explode('&', $parts['query']) as $pair) {
            [$name] = explode('=', $pair, 2);
            $pairs[] = preg_match(self::SENSITIVE_PARAMETER, rawurldecode($name)) === 1 ? $name . '=' . self::MASK : $pair;
        }

        return $url . '?' . implode('&', $pairs);
    }
}
