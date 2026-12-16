<?php

declare(strict_types=1);

namespace SSOJet\Tests\Laravel;

use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use SSOJet\Http\RetryPolicy;
use SSOJet\Laravel\SSOJetServiceProvider;
use SSOJet\SSOJetClient;
use SSOJet\Tests\Support\FixedClock;
use SSOJet\Tests\Support\MockOidcProvider;
use SSOJet\Tests\Support\RecordingSleeper;

abstract class LaravelTestCase extends TestCase
{
    protected MockOidcProvider $idp;

    protected function getPackageProviders($app): array
    {
        return [SSOJetServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['SSOJet' => \SSOJet\Laravel\Facades\SSOJet::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $app['config']->set('app.url', 'https://app.example.com');
        $app['config']->set('ssojet.domain', 'acme.auth.ssojet.test');
        $app['config']->set('ssojet.client_id', MockOidcProvider::CLIENT_ID);
        $app['config']->set('ssojet.client_secret', MockOidcProvider::CLIENT_SECRET);
        $app['config']->set('ssojet.cache_store', 'array');
        $app['config']->set('ssojet.management.client_id', 'm2m');
        $app['config']->set('ssojet.management.client_secret', 'm2m_secret');
    }

    protected function defineRoutes($router): void
    {
        Route::middleware(['web', 'ssojet.auth'])->get('/dashboard', static fn () => response()->json([
            'sub' => request()->attributes->get('ssojet_user')['sub'] ?? null,
            'facade' => \SSOJet\Laravel\Facades\SSOJet::user()['email'] ?? null,
        ]));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->idp = new MockOidcProvider(new FixedClock(time()));
        $this->app->instance(SSOJetClient::class, new SSOJetClient(
            [
                'domain' => 'acme.auth.ssojet.test',
                'client_id' => MockOidcProvider::CLIENT_ID,
                'client_secret' => MockOidcProvider::CLIENT_SECRET,
                'redirect_uri' => 'https://app.example.com/auth/callback',
            ],
            $this->idp->client(),
            clock: $this->idp->clock,
            retryPolicy: RetryPolicy::none(),
            sleeper: new RecordingSleeper(),
        ));
    }
}
