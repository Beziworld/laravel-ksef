<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Fa3;

/**
 * Payment methods of the FormaPlatnosci field.
 */
enum PaymentMethod: int
{
    case Cash = 1;
    case Card = 2;
    case Voucher = 3;
    case Cheque = 4;
    case Credit = 5;
    case Transfer = 6;
    case Mobile = 7;
}
