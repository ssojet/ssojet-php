<?php

declare(strict_types=1);

namespace SSOJet\Laravel;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Psr\SimpleCache\CacheInterface;
use SSOJet\Laravel\Http\Middleware\Authenticate;
use SSOJet\Management\ManagementClient;
use SSOJet\SSOJetClient;

final class SSOJetServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/ssojet.php', 'ssojet');

        $this->app->singleton(SSOJetClient::class, static function (Application $app): SSOJetClient {
            /** @var array<string, mixed> $config */
            $config = $app->make(Config::class)->get('ssojet');
            $redirect = $config['redirect_uri'] ?? null;
            if (!\is_string($redirect) || $redirect === '') {
                $redirect = $app->make(UrlGenerator::class)->route('ssojet.callback');
            }

            return new SSOJetClient([
                'domain' => $config['domain'] ?? null,
                'issuer' => $config['issuer'] ?? null,
                'client_id' => $config['client_id'] ?? null,
                'client_secret' => $config['client_secret'] ?? null,
                'redirect_uri' => $redirect,
                'scope' => $config['scope'] ?? null,
                'authorization_params' => $config['authorization_params'] ?? [],
                'post_logout_redirect_uri' => $config['post_logout_redirect_uri'] ?? null,
                'leeway' => $config['leeway'] ?? 60,
            ], cache: self::cache($app, $config));
        });

        $this->app->singleton(ManagementClient::class, static function (Application $app): ManagementClient {
            /** @var array<string, mixed> $config */
            $config = $app->make(Config::class)->get('ssojet');
            /** @var array<string, mixed> $management */
            $management = \is_array($config['management'] ?? null) ? $config['management'] : [];

            return new ManagementClient($management, cache: self::cache($app, $config));
        });

        $this->app->singleton(SSOJetAuth::class, static fn (Application $app): SSOJetAuth => new SSOJetAuth($app));
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('ssojet.auth', Authenticate::class);

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../../config/ssojet.php' => $this->app->configPath('ssojet.php')], 'ssojet-config');
        }

        if ($this->app->make(Config::class)->get('ssojet.routes.enabled', true) === true && !$this->routesCached()) {
            $this->loadRoutesFrom(__DIR__ . '/../../routes/ssojet.php');
        }
    }

    private function routesCached(): bool
    {
        return $this->app instanceof \Illuminate\Foundation\Application && $this->app->routesAreCached();
    }

    /** @param array<string, mixed> $config */
    private static function cache(Application $app, array $config): CacheInterface
    {
        $store = $config['cache_store'] ?? null;

        // Laravel's cache repository implements PSR-16.
        return $app->make(CacheFactory::class)->store(\is_string($store) && $store !== '' ? $store : null);
    }
}
