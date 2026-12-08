<?php

declare(strict_types=1);

namespace Beziworld\Ksef;

use Beziworld\Ksef\Events\InvoiceReceived;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Incremental download of invoices with the permanent storage high water mark (HWM).
 *
 * Invoices are queried by their permanent storage date in ascending order,
 * restricted to the HWM, below which KSeF guarantees the result is complete.
 * Every downloaded invoice is dispatched as an InvoiceReceived event and the
 * position (the cursor) is kept in the cache after every invoice, so the next
 * run continues where the previous one stopped, also after an error.
 *
 * KSeF allows 20 metadata queries and 64 invoice downloads per hour, so runs
 * should be scheduled at most every 15 minutes and limited when a large
 * backlog is expected. The cursor position is inclusive: the invoice at the
 * cursor may be delivered again, which listeners must tolerate.
 */
final class InvoiceSync
{
    /**
     * Number of days read on the first run, when no cursor and no start date are given.
     */
    public const int INITIAL_DAYS = 30;

    /**
     * Length of one query window; KSeF accepts at most 100 days.
     */
    private const int WINDOW_DAYS = 90;

    private const int PAGE_SIZE = 250;

    public function __construct(
        private readonly KsefClient $client,
        private readonly CacheFactory $cache,
        private readonly Dispatcher $events,
    ) {}

    /**
     * Downloads the invoices stored since the cursor and dispatches an event for each.
     *
     * @param 'Subject1'|'Subject2'|'Subject3'|'SubjectAuthorized' $subjectType Subject2 reads received invoices.
     * @param int|null $limit Maximum number of invoices to download in this run.
     * @param DateTimeInterface|string|null $since Start date overriding the stored cursor.
     * @return int Number of invoices dispatched.
     */
    public function fetch(string $subjectType = 'Subject2', ?int $limit = null, DateTimeInterface|string|null $since = null): int
    {
        $from = $since !== null ? CarbonImmutable::parse($since) : ($this->cursor($subjectType) ?? CarbonImmutable::now()->subDays(self::INITIAL_DAYS));
        $processed = 0;

        while (true) {
            $now = CarbonImmutable::now();
            $to = $from->addDays(self::WINDOW_DAYS)->min($now);
            $pageOffset = 0;

            while (true) {
                $page = $this->client->queryInvoices($subjectType, $from, $to, 'PermanentStorage', $pageOffset, self::PAGE_SIZE, [], true);
                $last = null;

                foreach ($page->invoices as $metadata) {
                    if ($limit !== null && $processed >= $limit) {
                        return $processed;
                    }

                    $this->events->dispatch(new InvoiceReceived($metadata, $this->client->invoice($metadata->ksefNumber), $subjectType));
                    $processed++;

                    if ($metadata->permanentStorageDate !== null) {
                        $last = $metadata->permanentStorageDate;
                        $this->remember($subjectType, $last);
                    }
                }

                if ($page->isTruncated && $last !== null) {
                    // KSeF stopped at its result limit: continue from the last stored invoice.
                    $from = $last;
                    $pageOffset = 0;

                    continue;
                }

                if (! $page->hasMore) {
                    break;
                }

                $pageOffset++;
            }

            $hwm = $page->permanentStorageHwmDate;
            $cursor = $hwm !== null && $hwm->lessThan($to) ? $hwm : $to;
            $this->remember($subjectType, $cursor);

            if ($cursor->lessThan($to) || $to->greaterThanOrEqualTo($now)) {
                return $processed;
            }

            $from = $cursor;
        }
    }

    /**
     * Position from which the next run starts, or null before the first run.
     */
    public function cursor(string $subjectType = 'Subject2'): ?CarbonImmutable
    {
        $value = $this->store()->get($this->key($subjectType));

        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : null;
    }

    /**
     * Forgets the cursor, so the next run starts from the initial period or the given date.
     */
    public function reset(string $subjectType = 'Subject2'): void
    {
        $this->store()->forget($this->key($subjectType));
    }

    private function remember(string $subjectType, CarbonImmutable $cursor): void
    {
        $this->store()->forever($this->key($subjectType), $cursor->format('Y-m-d\TH:i:s.uP'));
    }

    private function key(string $subjectType): string
    {
        $config = $this->client->config();

        return sprintf('%s:%s:%s:hwm:%s', $config->cachePrefix, $config->environment->value, $config->nip, $subjectType);
    }

    private function store(): Repository
    {
        return $this->cache->store($this->client->config()->cacheStore);
    }
}
