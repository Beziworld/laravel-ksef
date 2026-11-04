<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Exceptions;

/**
 * Raised when an FA(3) invoice is incomplete or does not validate against the schema.
 */
final class InvalidInvoice extends KsefException
{
    /**
     * @param list<string> $errors
     */
    public function __construct(string $message, private readonly array $errors = [])
    {
        parent::__construct($message);
    }

    public static function missing(string $what): self
    {
        return new self(sprintf('The invoice has no %s.', $what));
    }

    /**
     * @param list<string> $errors
     */
    public static function schema(array $errors): self
    {
        return new self('The invoice does not match the FA(3) schema: ' . implode('; ', $errors), $errors);
    }

    /**
     * @return list<string>
     */
    public function errors(): array
    {
        return $this->errors;
    }
}
