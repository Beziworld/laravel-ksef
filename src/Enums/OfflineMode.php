<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Enums;

/**
 * Circumstances in which an invoice is issued outside KSeF and submitted later.
 *
 * KSeF itself only records that an invoice was sent in offline mode; the
 * mode is kept with the offline invoice for the record and for computing the
 * submission deadline:
 *
 * - Offline24: chosen by the taxpayer, submit by the next working day after the issue date.
 * - Unavailability: KSeF unavailability announced by the Ministry of Finance,
 *   submit by the next working day after it ends.
 * - Emergency: KSeF failure announced by the Ministry of Finance, submit
 *   within 7 working days after it ends.
 *
 * A total failure needs no FA(3), no QR codes and no submission, so it has no case here.
 */
enum OfflineMode: string
{
    case Offline24 = 'offline24';
    case Unavailability = 'offline';
    case Emergency = 'emergency';
}
