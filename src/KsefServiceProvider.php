<?php

declare(strict_types=1);

namespace Beziworld\Ksef;

use Beziworld\Ksef\Console\FetchInvoicesCommand;
use Beziworld\Ksef\Console\PingCommand;
use Composer\InstalledVersions;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * Registers the KSeF client, the console commands and the "about" section.
 */
final class KsefServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/ksef.php', 'ksef');

        $this->app->singleton(KsefConfig::class, static function (Application $app): KsefConfig {
            /** @var array<string, mixed> $config */
            $config = $app->make(Config::class)->get('ksef', []);

            return KsefConfig::fromArray($config);
        });

        $this->app->singleton(KsefClient::class, static function (Application $app): KsefClient {
            $config = $app->make(KsefConfig::class);
            $logger = $config->logChannel === null ? null : $app->make('log')->channel($config->logChannel);

            return new KsefClient(
                $config,
                $app->make(HttpFactory::class),
                $app->make(CacheFactory::class),
                $logger instanceof LoggerInterface ? $logger : null,
            );
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/ksef.php' => $this->app->configPath('ksef.php')], 'ksef-config');
            $this->commands([FetchInvoicesCommand::class, PingCommand::class]);
            $this->registerAboutSection();
        }
    }

    /**
     * Adds a "Ksef" section to "php artisan about" without revealing any credential.
     */
    private function registerAboutSection(): void
    {
        if (! class_exists(AboutCommand::class)) {
            return;
        }

        AboutCommand::add('Ksef', function (): array {
            $config = $this->app->make(Config::class);
            $configured = static fn(string $key): bool => is_string($value = $config->get($key)) && trim($value) !== '';
            $method = $config->get('ksef.auth_method');
            $method = is_string($method) && $method !== '' ? strtolower($method) : ($configured('ksef.token') || ! $configured('ksef.certificate.path') ? 'token' : 'certificate');
            $credentials = $method === 'certificate' ? $configured('ksef.certificate.path') : $configured('ksef.token');
            $status = static fn(bool $ok): string => $ok ? '<fg=green;options=bold>CONFIGURED</>' : '<fg=yellow;options=bold>MISSING</>';
            $environment = $config->get('ksef.environment', 'test');

            return [
                'Version' => InstalledVersions::isInstalled('beziworld/laravel-ksef')
                    ? (string) InstalledVersions::getPrettyVersion('beziworld/laravel-ksef')
                    : 'unknown',
                'Environment' => is_string($environment) && $environment !== '' ? strtolower($environment) : 'test',
                'NIP' => $status($configured('ksef.nip')),
                'Authentication' => $method === 'certificate' ? 'certificate (XAdES)' : 'KSeF token',
                'Credentials' => $status($credentials),
                'Offline certificate' => $configured('ksef.offline_certificate.path') ? $status(true) : 'none',
                'Log channel' => is_string($channel = $config->get('ksef.log.channel')) && $channel !== '' ? $channel : 'none',
            ];
        });
    }
}
