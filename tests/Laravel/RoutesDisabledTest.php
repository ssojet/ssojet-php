<?php

declare(strict_types=1);

namespace SSOJet\Tests\Laravel;

use Orchestra\Testbench\TestCase;
use SSOJet\Laravel\SSOJetServiceProvider;

final class RoutesDisabledTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [SSOJetServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('ssojet.routes.enabled', false);
    }

    public function testRoutesCanBeDisabled(): void
    {
        self::assertNull($this->app['router']->getRoutes()->getByName('ssojet.login'));
    }
}
