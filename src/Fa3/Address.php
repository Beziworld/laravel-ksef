<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Fa3;

/**
 * Address in the FA(3) TAdres form: country code and up to two free-text lines.
 */
final readonly class Address
{
    public function __construct(
        public string $line1,
        public ?string $line2 = null,
        public string $countryCode = 'PL',
    ) {}

    /**
     * Builds the two address lines from typical Polish address parts.
     */
    public static function polish(string $street, string $postalCode, string $city): self
    {
        return new self($street, trim($postalCode . ' ' . $city));
    }
}
