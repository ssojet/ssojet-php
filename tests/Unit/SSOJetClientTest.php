<?php

declare(strict_types=1);

namespace SSOJet\Tests\Unit;

use SSOJet\Exception\CallbackException;
use SSOJet\Exception\ConfigurationException;
use SSOJet\Exception\DiscoveryException;
use SSOJet\Exception\IdTokenException;
use SSOJet\Exception\TokenException;
use SSOJet\Oidc\Pkce;
use SSOJet\Oidc\TokenSet;
use SSOJet\Oidc\Transaction;
use SSOJet\Tests\Support\ArrayCache;
use SSOJet\Tests\Support\MockOidcProvider;

final class SSOJetClientTest extends OidcTestCase
{
    public function testAuthorizationUrlCarriesPkceStateAndNonce(): void
    {
        $request = $this->client(['authorization_params' => ['connection' => 'okta']])
            ->createAuthorizationRequest('/dashboard?tab=1', ['login_hint' => 'ada@example.com']);
        $tx = $request->transaction;

        self::assertStringStartsWith('https://acme.auth.ssojet.test/authorize?', $request->url);
        parse_str((string) parse_url($request->url, \PHP_URL_QUERY), $q);
        self::assertSame('code', $q['response_type']);
        self::assertSame(MockOidcProvider::CLIENT_ID, $q['client_id']);
        self::assertSame('https://app.example.com/auth/callback', $q['redirect_uri']);
        self::assertSame('openid profile email offline_access', $q['scope']);
        self::assertSame($tx->state, $q['state']);
        self::assertSame($tx->nonce, $q['nonce']);
        self::assertSame('S256', $q['code_challenge_method']);
        self::assertSame(Pkce::challenge($tx->codeVerifier), $q['code_challenge']);
        self::assertSame('okta', $q['connection']);
        self::assertSame('ada@example.com', $q['login_hint']);
        self::assertSame('/dashboard?tab=1', $tx->returnTo);
        self::assertArrayNotHasKey('code_verifier', $q, 'the verifier never leaves the server');
        self::assertStringNotContainsString($tx->codeVerifier, $request->url);
    }

    public function testStateNonceAndVerifierAreRandomAndStrong(): void
    {
        $client = $this->client();
        $a = $client->createAuthorizationRequest()->transaction;
        $b = $client->createAuthorizationRequest()->transaction;

        foreach ([$a->state, $a->nonce, $a->codeVerifier] as $value) {
            self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $value);
        }
        self::assertNotSame($a->state, $b->state);
        self::assertNotSame($a->nonce, $b->nonce);
        self::assertNotSame($a->codeVerifier, $b->codeVerifier);
        self::assertNotSame($a->state, $a->nonce);
    }

    public function testPkceChallengeMatchesRfc7636Example(): void
    {
        // RFC 7636 Appendix B.
        self::assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', Pkce::challenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'));
    }

    public function testOpenRedirectReturnToIsNeutralised(): void
    {
        $tx = $this->client()->createAuthorizationRequest('https://evil.example/x')->transaction;
        self::assertSame('/', $tx->returnTo);
    }

    public function testReservedAuthorizationParamsCannotBeOverridden(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->client()->createAuthorizationRequest(null, ['redirect_uri' => 'https://evil.example']);
    }

    public function testReservedParamsCannotBeConfigured(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->client(['authorization_params' => ['state' => 'fixed']]);
    }

    public function testSuccessfulCallbackExchangesCodeAndVerifiesToken(): void
    {
        $client = $this->client();
        $tx = $client->createAuthorizationRequest('/home')->transaction;
        $this->idp->tokenResponse = [
            'access_token' => 'at_1', 'refresh_token' => 'rt_1', 'expires_in' => 600, 'token_type' => 'Bearer', 'scope' => 'openid',
            'id_token' => $this->idp->idToken(['nonce' => $tx->nonce]),
        ];

        $result = $client->handleCallback(['code' => 'code_1', 'state' => $tx->state, 'iss' => MockOidcProvider::ISSUER], $tx);

        self::assertSame('user_1', $result->claims['sub']);
        self::assertSame('at_1', $result->tokens->accessToken);
        self::assertSame('rt_1', $result->tokens->refreshToken);
        self::assertSame($this->idp->clock->now + 600, $result->tokens->expiresAt);
        self::assertSame('openid', $result->tokens->scope);
        self::assertSame('/home', $result->returnTo);

        $req = $this->idp->lastRequest('/oauth2/token');
        self::assertNotNull($req);
        self::assertSame('POST', $req->getMethod());
        self::assertSame('application/x-www-form-urlencoded', $req->getHeaderLine('Content-Type'));
        self::assertSame('Basic ' . base64_encode(MockOidcProvider::CLIENT_ID . ':' . MockOidcProvider::CLIENT_SECRET), $req->getHeaderLine('Authorization'));
        parse_str((string) $req->getBody(), $form);
        self::assertSame([
            'grant_type' => 'authorization_code',
            'code' => 'code_1',
            'redirect_uri' => 'https://app.example.com/auth/callback',
            'code_verifier' => $tx->codeVerifier,
        ], $form);
        self::assertStringNotContainsString(MockOidcProvider::CLIENT_SECRET, (string) $req->getBody());
    }

    public function testCallbackWithReplayedNonceFails(): void
    {
        $client = $this->client();
        $tx = $client->createAuthorizationRequest()->transaction;
        $this->idp->tokenResponse = ['access_token' => 'at', 'id_token' => $this->idp->idToken(['nonce' => 'from-another-login'])];

        $this->expectException(IdTokenException::class);
        $client->handleCallback(['code' => 'c', 'state' => $tx->state], $tx);
    }

    public function testCallbackErrorFromProvider(): void
    {
        $tx = $this->tx();
        try {
            $this->client()->handleCallback(['error' => 'access_denied', 'error_description' => '<script>x</script>'], $tx);
            self::fail('expected exception');
        } catch (CallbackException $e) {
            self::assertSame('SSOJet returned the error "access_denied"', $e->getMessage());
            self::assertSame('<script>x</script>', $e->errorDescription);
        }
        self::assertSame(0, $this->idp->count('/oauth2/token'));
    }

    public function testHostileErrorCodeIsNotEchoed(): void
    {
        $this->expectExceptionObject(new CallbackException('SSOJet returned the error "unknown_error"'));
        $this->client()->handleCallback(['error' => '<img src=x>'], $this->tx());
    }

    public function testStateMismatchIsRejectedBeforeAnyNetworkCall(): void
    {
        $tx = $this->tx();
        $this->idp->requests = [];
        try {
            $this->client()->handleCallback(['code' => 'c', 'state' => 'forged'], $tx);
            self::fail('expected exception');
        } catch (CallbackException $e) {
            self::assertStringContainsString('state', $e->getMessage());
        }
        self::assertSame([], $this->idp->requests);
    }

    public function testMissingStateIsRejected(): void
    {
        $this->expectException(CallbackException::class);
        $this->client()->handleCallback(['code' => 'c'], $this->tx());
    }

    public function testArrayStateIsRejected(): void
    {
        $this->expectException(CallbackException::class);
        $this->client()->handleCallback(['code' => 'c', 'state' => ['a']], $this->tx());
    }

    public function testMissingCodeIsRejected(): void
    {
        $tx = $this->tx();
        $this->expectExceptionObject(new CallbackException('The callback has no authorization code'));
        $this->client()->handleCallback(['state' => $tx->state], $tx);
    }

    public function testIssParameterMismatchIsRejected(): void
    {
        $tx = $this->tx();
        $this->expectExceptionObject(new CallbackException('The iss parameter does not match the provider (RFC 9207)'));
        $this->client()->handleCallback(['code' => 'c', 'state' => $tx->state, 'iss' => 'https://evil.example/'], $tx);
    }

    public function testExpiredTransactionIsRejected(): void
    {
        $tx = $this->tx();
        $this->idp->clock->advance(601);
        $this->expectExceptionObject(new CallbackException('The login attempt has expired; start again'));
        $this->client()->handleCallback(['code' => 'c', 'state' => $tx->state], $tx);
    }

    public function testTokenEndpointErrorIsReportedWithoutSecrets(): void
    {
        $tx = $this->tx();
        $this->idp->tokenStatus = 400;
        $this->idp->tokenResponse = ['error' => 'invalid_grant', 'error_description' => 'code expired'];

        try {
            $this->client()->handleCallback(['code' => 'code_secret', 'state' => $tx->state], $tx);
            self::fail('expected exception');
        } catch (TokenException $e) {
            self::assertSame('invalid_grant', $e->oauthError);
            self::assertSame('Token request failed with HTTP 400 (invalid_grant)', $e->getMessage());
            self::assertStringNotContainsString('code_secret', $e->getMessage());
            self::assertStringNotContainsString(MockOidcProvider::CLIENT_SECRET, $e->getMessage());
        }
        self::assertSame(1, $this->idp->count('/oauth2/token'), 'code exchange is never retried');
    }

    public function testTokenEndpointServerErrorIsNotRetried(): void
    {
        $tx = $this->tx();
        $this->idp->tokenStatus = 503;
        $this->idp->tokenResponse = [];

        $this->expectException(TokenException::class);
        try {
            $this->client()->handleCallback(['code' => 'c', 'state' => $tx->state], $tx);
        } finally {
            self::assertSame(1, $this->idp->count('/oauth2/token'));
        }
    }

    public function testMissingIdTokenIsRejected(): void
    {
        $tx = $this->tx();
        $this->idp->tokenResponse = ['access_token' => 'at'];
        $this->expectException(TokenException::class);
        $this->expectExceptionMessage('no id_token');
        $this->client()->handleCallback(['code' => 'c', 'state' => $tx->state], $tx);
    }

    public function testMissingAccessTokenIsRejected(): void
    {
        $this->idp->tokenResponse = ['id_token' => 'x'];
        $this->expectExceptionObject(new TokenException('The token response has no access_token'));
        $this->client()->exchangeCode('c', 'v');
    }

    public function testRefreshKeepsOldRefreshTokenWhenNotRotated(): void
    {
        $this->idp->tokenResponse = ['access_token' => 'at_2', 'expires_in' => 60];
        $tokens = $this->client()->refreshTokens('rt_old');

        self::assertSame('at_2', $tokens->accessToken);
        self::assertSame('rt_old', $tokens->refreshToken);
        parse_str((string) $this->idp->lastRequest('/oauth2/token')?->getBody(), $form);
        self::assertSame(['grant_type' => 'refresh_token', 'refresh_token' => 'rt_old'], $form);
    }

    public function testRefreshUsesRotatedTokenAndVerifiesIdToken(): void
    {
        $this->idp->tokenResponse = ['access_token' => 'at_2', 'refresh_token' => 'rt_new', 'id_token' => $this->idp->idToken(['aud' => 'wrong'])];
        $this->expectException(IdTokenException::class);
        $this->client()->refreshTokens('rt_old');
    }

    public function testRefreshRotates(): void
    {
        $this->idp->tokenResponse = ['access_token' => 'at_2', 'refresh_token' => 'rt_new', 'id_token' => $this->idp->idToken()];
        self::assertSame('rt_new', $this->client()->refreshTokens('rt_old')->refreshToken);
    }

    public function testLogoutUrlIsNullWithoutEndSessionEndpoint(): void
    {
        self::assertNull($this->client()->getLogoutUrl('idt'));
    }

    public function testLogoutUrlWhenSupported(): void
    {
        $this->idp->discoveryOverrides = ['end_session_endpoint' => 'https://acme.auth.ssojet.test/logout'];
        $url = $this->client(['post_logout_redirect_uri' => 'https://app.example.com/'])->getLogoutUrl('idt', null, 'st');

        self::assertSame('https://acme.auth.ssojet.test/logout?client_id=client_abc&id_token_hint=idt&post_logout_redirect_uri=https%3A%2F%2Fapp.example.com%2F&state=st', $url);
    }

    public function testUserInfo(): void
    {
        $info = $this->client()->getUserInfo('at_1', 'user_1');
        self::assertSame('ada@example.com', $info['email']);
        self::assertSame('Bearer at_1', $this->idp->lastRequest('/userinfo')?->getHeaderLine('Authorization'));
    }

    public function testUserInfoSubMismatchIsRejected(): void
    {
        $this->expectException(TokenException::class);
        $this->client()->getUserInfo('at_1', 'someone_else');
    }

    public function testUserInfoUnavailable(): void
    {
        $this->idp->discoveryOverrides = ['userinfo_endpoint' => null];
        $this->expectException(TokenException::class);
        $this->client()->getUserInfo('at');
    }

    public function testDiscoveryIssuerMismatch(): void
    {
        $this->idp->discoveryOverrides = ['issuer' => 'https://evil.example/'];
        $this->expectException(DiscoveryException::class);
        $this->client()->metadata();
    }

    public function testDiscoveryRequiresHttpsEndpoints(): void
    {
        $this->idp->discoveryOverrides = ['token_endpoint' => 'http://acme.auth.ssojet.test/token'];
        $this->expectException(DiscoveryException::class);
        $this->client()->metadata();
    }

    public function testDiscoveryRequiresFields(): void
    {
        $this->idp->discoveryOverrides = ['jwks_uri' => ''];
        $this->expectException(DiscoveryException::class);
        $this->client()->metadata();
    }

    public function testDiscoveryIsCachedInPsr16(): void
    {
        $cache = new ArrayCache();
        $this->client([], $cache)->createAuthorizationRequest();
        $this->client([], $cache)->createAuthorizationRequest();

        self::assertSame(1, $this->idp->count('/openid-configuration'));
        self::assertContains(3600, $cache->ttls);
    }

    public function testBrokenCacheIsNotFatal(): void
    {
        $cache = new ArrayCache();
        $cache->broken = true;
        $claims = $this->client([], $cache)->verifyIdToken($this->idp->idToken());
        self::assertSame('user_1', $claims['sub']);
    }

    public function testJwksIsSharedThroughCache(): void
    {
        $cache = new ArrayCache();
        $this->client([], $cache)->verifyIdToken($this->idp->idToken());
        $this->client([], $cache)->verifyIdToken($this->idp->idToken());
        self::assertSame(1, $this->idp->count('/jwks.json'));
    }

    public function testTransactionRoundTrip(): void
    {
        $tx = $this->tx();
        self::assertEquals($tx, Transaction::fromArray($tx->toArray()));
    }

    public function testTamperedTransactionIsRejected(): void
    {
        $data = $this->tx()->toArray();
        $data['state'] = '';
        $this->expectException(CallbackException::class);
        Transaction::fromArray($data);
    }

    public function testTokenSetExpiry(): void
    {
        $t = new TokenSet('a', 1000);
        self::assertTrue($t->isExpired(950));
        self::assertFalse($t->isExpired(900));
        self::assertEquals($t, TokenSet::fromArray($t->toArray()));
    }

    private function tx(): Transaction
    {
        return $this->client()->createAuthorizationRequest()->transaction;
    }

    /** @return iterable<string, array{string, \GuzzleHttp\Psr7\Response, class-string<\Throwable>}> */
    public static function brokenEndpoints(): iterable
    {
        $json = static fn (string $b, int $s = 200) => new \GuzzleHttp\Psr7\Response($s, [], $b);
        yield 'discovery 500' => ['/.well-known/openid-configuration', $json('', 500), DiscoveryException::class];
        yield 'discovery not json' => ['/.well-known/openid-configuration', $json('<html>'), DiscoveryException::class];
        yield 'jwks 500' => ['/.well-known/jwks.json', $json('', 500), DiscoveryException::class];
        yield 'jwks without keys' => ['/.well-known/jwks.json', $json('{"x":1}'), DiscoveryException::class];
        yield 'userinfo 401' => ['/userinfo', $json('{}', 401), TokenException::class];
        yield 'userinfo not json' => ['/userinfo', $json('nope'), TokenException::class];
    }

    /** @param class-string<\Throwable> $exception */
    #[\PHPUnit\Framework\Attributes\DataProvider('brokenEndpoints')]
    public function testBrokenProviderEndpoints(string $path, \GuzzleHttp\Psr7\Response $response, string $exception): void
    {
        $this->idp->overrides[$path] = $response;
        $this->expectException($exception);
        $client = $this->client();
        $client->verifyIdToken($this->idp->idToken());
        $client->getUserInfo('at');
    }

    public function testUnreachableProviderIsADiscoveryError(): void
    {
        $client = new \SSOJet\SSOJetClient(
            ['domain' => 'acme.auth.ssojet.test', 'client_id' => 'c', 'client_secret' => 's', 'redirect_uri' => 'https://app.test/cb'],
            new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
                new \GuzzleHttp\Exception\ConnectException('down', new \GuzzleHttp\Psr7\Request('GET', 'https://x')),
            ]))]),
            retryPolicy: \SSOJet\Http\RetryPolicy::none(),
        );
        $this->expectException(DiscoveryException::class);
        $client->metadata();
    }

    public function testInMemoryCacheExpires(): void
    {
        $clock = new \SSOJet\Tests\Support\FixedClock();
        $cache = new \SSOJet\Support\Cache(null, $clock);
        $cache->set('k', 'v', 10);
        self::assertSame('v', $cache->get('k'));
        $clock->advance(10);
        self::assertNull($cache->get('k'));
        $cache->set('k', 'v', 10);
        $cache->delete('k');
        self::assertNull($cache->get('k'));

        $broken = new ArrayCache();
        $broken->broken = true;
        $psr = new \SSOJet\Support\Cache($broken, $clock);
        $psr->set('k', 'v', 1);
        $psr->delete('k');
        self::assertNull($psr->get('k'));
    }
}
