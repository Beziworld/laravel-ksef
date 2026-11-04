<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Fa3;

/**
 * VAT rates accepted in the P_12 field of an FA(3) invoice line.
 *
 * Plain "0" does not exist in FA(3): zero-rated sales must state whether
 * they are domestic (0 KR), intra-community supply (0 WDT) or export (0 EX).
 */
enum VatRate: string
{
    case Rate23 = '23';
    case Rate22 = '22';
    case Rate8 = '8';
    case Rate7 = '7';
    case Rate5 = '5';
    case Rate4 = '4';
    case Rate3 = '3';
    case ZeroDomestic = '0 KR';
    case ZeroIntraCommunity = '0 WDT';
    case ZeroExport = '0 EX';
    case Exempt = 'zw';
    case ReverseCharge = 'oo';
    case OutOfScope = 'np I';
    case OutOfScopeServicesEu = 'np II';

    /**
     * Rate as a fraction, zero for every non-percentage rate.
     */
    public function fraction(): float
    {
        return is_numeric($this->value) ? ((int) $this->value) / 100 : 0.0;
    }

    /**
     * Suffix of the P_13_x (net) and P_14_x (VAT) summary fields the rate belongs to.
     */
    public function summaryField(): string
    {
        return match ($this) {
            self::Rate23, self::Rate22 => '1',
            self::Rate8, self::Rate7 => '2',
            self::Rate5 => '3',
            self::Rate4, self::Rate3 => '4',
            self::ZeroDomestic => '6_1',
            self::ZeroIntraCommunity => '6_2',
            self::ZeroExport => '6_3',
            self::Exempt => '7',
            self::OutOfScope => '8',
            self::OutOfScopeServicesEu => '9',
            self::ReverseCharge => '10',
        };
    }

    /**
     * Whether the summary has a P_14_x VAT amount next to the net amount.
     */
    public function hasTaxAmount(): bool
    {
        return in_array($this->summaryField(), ['1', '2', '3', '4'], true);
    }
}
