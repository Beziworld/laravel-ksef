<?php

declare(strict_types=1);

namespace Beziworld\Ksef\Console;

use Beziworld\Ksef\Exceptions\KsefException;
use Beziworld\Ksef\KsefClient;
use Illuminate\Console\Command;

/**
 * Verifies the credentials by authenticating and reading the limits of the context.
 */
final class PingCommand extends Command
{
    /** @var string */
    protected $signature = 'ksef:ping';

    /** @var string */
    protected $description = 'Check the KSeF credentials and connection with a read-only request';

    public function handle(): int
    {
        try {
            $client = $this->laravel->make(KsefClient::class);
            $limits = $client->limits();
        } catch (KsefException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $online = is_array($limits['onlineSession'] ?? null) ? $limits['onlineSession'] : [];

        $this->components->info(sprintf(
            'Connected to KSeF (%s) for NIP %s with a %s: up to %s invoices per interactive session.',
            $client->config()->environment->value,
            $client->config()->nip,
            $client->config()->usesCertificate() ? 'certificate' : 'KSeF token',
            is_numeric($online['maxInvoices'] ?? null) ? (string) $online['maxInvoices'] : 'unknown',
        ));

        return self::SUCCESS;
    }
}
