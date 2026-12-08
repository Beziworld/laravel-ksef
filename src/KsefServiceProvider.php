<?php

declare(strict_types=1);

namespace Beziworld\Ksef;

use Beziworld\Ksef\Console\FetchInvoicesCommand;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the KSeF client and the console commands.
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

        $this->app->singleton(KsefClient::class, static fn(Application $app): KsefClient => new KsefClient(
            $app->make(KsefConfig::class),
            $app->make(HttpFactory::class),
            $app->make(CacheFactory::class),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/ksef.php' => $this->app->configPath('ksef.php')], 'ksef-config');
            $this->commands([FetchInvoicesCommand::class]);
        }
    }
}
