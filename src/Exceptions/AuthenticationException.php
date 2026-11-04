<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Exceptions;

/**
 * Raised when KSeF does not authenticate the application (invalid or revoked token, missing permissions).
 */
final class AuthenticationException extends KsefException
{
    public static function failed(int $code, ?string $description): self
    {
        return new self(sprintf('KSeF authentication failed (%d): %s', $code, $description ?? 'unknown reason'), $code);
    }

    public static function timeout(): self
    {
        return new self('KSeF authentication is still in progress; try again later.');
    }

    public static function noCertificate(string $usage): self
    {
        return new self(sprintf('KSeF published no valid public key certificate for %s.', $usage));
    }
}
