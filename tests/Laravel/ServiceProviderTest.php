<?php

declare(strict_types=1);

namespace SSOJet\Tests\Laravel;

use Illuminate\Support\ServiceProvider;
use Orchestra\Testbench\TestCase;
use SSOJet\Laravel\SSOJetServiceProvider;
use SSOJet\Management\ManagementClient;
use SSOJet\SSOJetClient;

final class ServiceProviderTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [SSOJetServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.url', 'https://app.example.com');
        $app['config']->set('ssojet.domain', 'acme.auth.ssojet.com');
        $app['config']->set('ssojet.client_id', 'cid');
        $app['config']->set('ssojet.client_secret', 'secret');
        $app['config']->set('ssojet.management.client_id', 'm2m');
        $app['config']->set('ssojet.management.client_secret', 'm2m_secret');
    }

    public function testClientIsBuiltFromConfigWithCallbackRouteAsRedirect(): void
    {
        $client = $this->app->make(SSOJetClient::class);
        self::assertSame($client, $this->app->make(SSOJetClient::class));
        self::assertSame('https://acme.auth.ssojet.com/', $client->config->issuer);
        self::assertStringEndsWith('/auth/callback', $client->config->redirectUri);
    }

    public function testExplicitRedirectUriWins(): void
    {
        config(['ssojet.redirect_uri' => 'https://app.example.com/sso/cb']);
        $this->app->forgetInstance(SSOJetClient::class);
        self::assertSame('https://app.example.com/sso/cb', $this->app->make(SSOJetClient::class)->config->redirectUri);
    }

    public function testManagementClientIsBuiltFromConfig(): void
    {
        $m = $this->app->make(ManagementClient::class);
        self::assertSame('m2m', $m->config->clientId);
        self::assertSame('https://api.ssojet.com/api/v1', $m->config->apiUrl);
    }

    public function testRoutesAndMiddlewareAreRegistered(): void
    {
        $routes = $this->app['router']->getRoutes();
        self::assertSame(['GET', 'HEAD'], $routes->getByName('ssojet.login')?->methods());
        self::assertSame(['POST'], $routes->getByName('ssojet.logout')?->methods());
        self::assertContains('web', $routes->getByName('ssojet.callback')?->middleware() ?? []);
        self::assertArrayHasKey('ssojet.auth', $this->app['router']->getMiddleware());
    }

    public function testConfigIsPublishable(): void
    {
        $paths = ServiceProvider::pathsToPublish(SSOJetServiceProvider::class, 'ssojet-config');
        self::assertCount(1, $paths);
        self::assertStringEndsWith('config/ssojet.php', (string) array_key_first($paths));
    }
}
