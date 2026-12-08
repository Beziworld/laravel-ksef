<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Fa3;

/**
 * Line (FaWiersz) of a parsed invoice.
 *
 * Lines may be priced net (P_9A, P_11) or gross (P_9B, P_11A), so every
 * amount is optional. $vatRateCode keeps the raw P_12 value; $vatRate is
 * null when the code is not one of the VatRate cases.
 */
final readonly class InvoiceLine
{
    public function __construct(
        public int $number,
        public ?string $name,
        public ?string $unit,
        public ?float $quantity,
        public ?float $unitNetPrice,
        public ?float $unitGrossPrice,
        public ?float $netValue,
        public ?float $grossValue,
        public ?string $vatRateCode,
        public ?VatRate $vatRate,
        public ?string $gtu = null,
        public ?string $pkwiu = null,
        public ?string $gtin = null,
        public bool $before = false,
    ) {}
}
