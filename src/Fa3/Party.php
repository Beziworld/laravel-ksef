<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Fa3;

/**
 * Seller or buyer of an FA(3) invoice.
 *
 * A buyer is identified by a Polish NIP, an EU VAT number, a foreign tax
 * identifier or nothing at all (consumers, BrakID).
 */
final readonly class Party
{
    public const string ID_NIP = 'nip';

    public const string ID_EU_VAT = 'eu';

    public const string ID_FOREIGN = 'foreign';

    public const string ID_NONE = 'none';

    public function __construct(
        public string $name,
        public Address $address,
        public string $identifierType = self::ID_NIP,
        public ?string $identifier = null,
        public ?string $countryCode = null,
        public ?string $email = null,
        public ?string $phone = null,
    ) {}

    public static function company(string $nip, string $name, Address $address, ?string $email = null, ?string $phone = null): self
    {
        return new self($name, $address, self::ID_NIP, preg_replace('/\D/', '', $nip) ?? $nip, null, $email, $phone);
    }

    public static function euCompany(string $countryCode, string $vatNumber, string $name, Address $address): self
    {
        return new self($name, $address, self::ID_EU_VAT, $vatNumber, strtoupper($countryCode));
    }

    public static function foreignCompany(string $countryCode, string $taxId, string $name, Address $address): self
    {
        return new self($name, $address, self::ID_FOREIGN, $taxId, strtoupper($countryCode));
    }

    public static function consumer(string $name, Address $address, ?string $email = null): self
    {
        return new self($name, $address, self::ID_NONE, email: $email);
    }
}
