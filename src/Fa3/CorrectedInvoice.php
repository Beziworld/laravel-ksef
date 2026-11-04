<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Fa3;

use DateTimeInterface;

/**
 * Reference to the invoice a correction (KOR) relates to.
 *
 * $ksefNumber is null when the corrected invoice was issued outside KSeF.
 */
final readonly class CorrectedInvoice
{
    public function __construct(
        public string $number,
        public DateTimeInterface|string $issueDate,
        public ?string $ksefNumber = null,
    ) {}
}
