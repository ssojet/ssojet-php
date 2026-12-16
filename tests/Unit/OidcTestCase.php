<?php

declare(strict_types=1);

namespace SSOJet\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SSOJet\Http\RetryPolicy;
use SSOJet\SSOJetClient;
use SSOJet\Tests\Support\ArrayCache;
use SSOJet\Tests\Support\MockOidcProvider;
use SSOJet\Tests\Support\RecordingSleeper;

abstract class OidcTestCase extends TestCase
{
    protected MockOidcProvider $idp;

    protected function setUp(): void
    {
        $this->idp = new MockOidcProvider();
    }

    /** @param array<string, mixed> $overrides */
    protected function client(array $overrides = [], ?ArrayCache $cache = null): SSOJetClient
    {
        return new SSOJetClient(
            array_merge([
                'domain' => 'acme.auth.ssojet.test',
                'client_id' => MockOidcProvider::CLIENT_ID,
                'client_secret' => MockOidcProvider::CLIENT_SECRET,
                'redirect_uri' => 'https://app.example.com/auth/callback',
            ], $overrides),
            $this->idp->client(),
            cache: $cache,
            clock: $this->idp->clock,
            retryPolicy: new RetryPolicy(2),
            sleeper: new RecordingSleeper(),
        );
    }
}
