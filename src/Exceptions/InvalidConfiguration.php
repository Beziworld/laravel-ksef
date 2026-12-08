<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Exceptions;

/**
 * Raised when the package configuration is incomplete.
 */
final class InvalidConfiguration extends KsefException
{
    public static function missing(string $key, string $env): self
    {
        return new self(sprintf('KSeF "%s" is not configured. Set %s in the environment.', $key, $env));
    }

    public static function invalid(string $key, string $value, string $hint): self
    {
        return new self(sprintf('Invalid KSeF "%s" value "%s"; %s.', $key, $value, $hint));
    }

    public static function xadesMissing(): self
    {
        return new self('Certificate authentication requires the beziworld/laravel-xades package: composer require beziworld/laravel-xades');
    }

    public static function certificate(string $reason): self
    {
        return new self('The KSeF certificate cannot be used: ' . $reason . '.');
    }

    public static function unknownEnvironment(string $environment): self
    {
        return new self(sprintf('Unknown KSeF environment "%s"; use "test", "demo" or "production".', $environment));
    }
}
