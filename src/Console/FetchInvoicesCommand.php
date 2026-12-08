<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Console;

use Beziworld\Ksef\Exceptions\ApiException;
use Beziworld\Ksef\Exceptions\KsefException;
use Beziworld\Ksef\InvoiceSync;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Downloads new invoices incrementally and dispatches an InvoiceReceived event for each.
 */
final class FetchInvoicesCommand extends Command
{
    private const array SUBJECTS = ['Subject1', 'Subject2', 'Subject3', 'SubjectAuthorized'];

    /** @var string */
    protected $signature = 'ksef:fetch-invoices
        {--subject=Subject2 : Subject2 (received), Subject1 (issued), Subject3 or SubjectAuthorized}
        {--limit= : Maximum number of invoices to download in this run}
        {--since= : Start date overriding the stored position, e.g. 2026-11-01}
        {--reset : Forget the stored position before fetching}';

    /** @var string */
    protected $description = 'Download new KSeF invoices and dispatch an InvoiceReceived event for each';

    public function handle(InvoiceSync $sync): int
    {
        $subject = $this->option('subject');
        $limit = $this->option('limit');
        $since = $this->option('since');

        if (! is_string($subject) || ! in_array($subject, self::SUBJECTS, true)) {
            $this->components->error('The --subject option must be one of: ' . implode(', ', self::SUBJECTS) . '.');

            return self::INVALID;
        }

        if ($limit !== null && (! is_string($limit) || ! ctype_digit($limit) || (int) $limit < 1)) {
            $this->components->error('The --limit option must be a positive number.');

            return self::INVALID;
        }

        try {
            $start = is_string($since) && $since !== '' ? CarbonImmutable::parse($since) : null;
        } catch (Throwable) {
            $this->components->error('The --since option must be a date.');

            return self::INVALID;
        }

        if ($this->option('reset') === true) {
            $sync->reset($subject);
        }

        try {
            $count = $sync->fetch($subject, $limit !== null ? (int) $limit : null, $start);
        } catch (KsefException $exception) {
            $this->components->error($exception->getMessage());

            if ($exception instanceof ApiException && $exception->isRateLimited()) {
                $this->components->warn(sprintf('KSeF rate limit reached; the position is saved, run again in %d seconds.', $exception->retryAfter() ?? 60));
            }

            return self::FAILURE;
        }

        $cursor = $sync->cursor($subject);
        $this->components->info(sprintf('Downloaded %d invoice(s); next run starts at %s.', $count, $cursor?->toIso8601String() ?? 'the initial period'));

        return self::SUCCESS;
    }
}
