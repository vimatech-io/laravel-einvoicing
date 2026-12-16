<?php

declare(strict_types=1);

namespace Vimatech\EInvoicing;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Vimatech\EInvoicing\Enums\Format;
use Vimatech\EInvoicing\Exceptions\EInvoicingException;
use Vimatech\EInvoicing\Networks\NetworkManager;
use Vimatech\EInvoicing\Routing\EInvoiceRouter;

final class EInvoicingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/einvoicing.php', 'einvoicing');

        $this->app->singleton(NetworkManager::class, function (Application $app): NetworkManager {
            $config = $app->make(Repository::class);

            return new NetworkManager($app, $config->array('einvoicing'));
        });

        $this->app->singleton(EInvoiceRouter::class, function (Application $app): EInvoiceRouter {
            $config = $app->make(Repository::class);

            $routes = [];
            foreach ($config->array('einvoicing.routing') as $country => $network) {
                if ($network !== null) {
                    $routes[strtoupper((string) $country)] = self::networkKey("einvoicing.routing.{$country}", $network);
                }
            }

            $fallback = $config->get('einvoicing.fallback');

            return new EInvoiceRouter(
                $app->make(NetworkManager::class),
                $routes,
                $fallback === null ? null : self::networkKey('einvoicing.fallback', $fallback),
            );
        });

        $this->app->singleton(EInvoiceManager::class, function (Application $app): EInvoiceManager {
            $config = $app->make(Repository::class);
            $value = $config->string('einvoicing.default_format', Format::Ubl->value);
            $default = Format::tryFrom($value) ?? throw new EInvoicingException(sprintf(
                'The "einvoicing.default_format" setting is "%s", which is not one of %s. Fix it in config/einvoicing.php or in EINVOICING_FORMAT.',
                $value,
                implode(', ', array_column(Format::cases(), 'value')),
            ));

            return new EInvoiceManager(
                $app->make(NetworkManager::class),
                $app->make(EInvoiceRouter::class),
                $app->make(Dispatcher::class),
                $default,
            );
        });

        $this->app->alias(EInvoiceManager::class, 'einvoice');
    }

    private static function networkKey(string $setting, mixed $value): string
    {
        if (! is_string($value)) {
            throw new EInvoicingException(sprintf(
                'The "%s" setting must name a network key from einvoicing.networks, got %s.',
                $setting,
                get_debug_type($value),
            ));
        }

        return $value;
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/einvoicing.php' => $this->app->configPath('einvoicing.php'),
            ], 'einvoicing-config');
        }
    }

    /**
     * @return array<int, string>
     */
    public function provides(): array
    {
        return [
            EInvoiceManager::class,
            NetworkManager::class,
            EInvoiceRouter::class,
            'einvoice',
        ];
    }
}
