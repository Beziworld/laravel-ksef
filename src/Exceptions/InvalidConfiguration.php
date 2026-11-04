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

    public static function unknownEnvironment(string $environment): self
    {
        return new self(sprintf('Unknown KSeF environment "%s"; use "test", "demo" or "production".', $environment));
    }
}
