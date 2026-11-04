<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Fa3;

/**
 * Invoice line priced net (P_9A unit net price, P_11 net value).
 *
 * In a correction invoice, lines flagged with $before describe the state
 * before the correction (StanPrzed) and are not added to the totals.
 */
final readonly class Line
{
    public function __construct(
        public string $name,
        public float $quantity,
        public float $unitNetPrice,
        public VatRate $vatRate,
        public string $unit = 'szt.',
        public ?string $gtu = null,
        public ?string $pkwiu = null,
        public ?string $gtin = null,
        public bool $before = false,
    ) {}

    public function netValue(): float
    {
        return round($this->quantity * $this->unitNetPrice, 2);
    }
}
