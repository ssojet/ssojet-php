<?php

declare(strict_types=1);

namespace SSOJet\Tests\Laravel;

use SSOJet\Laravel\SSOJetAuth;
use SSOJet\Oidc\TokenSet;

final class AuthRoutesTest extends LaravelTestCase
{
    /** @return array{0: string, 1: array<string, mixed>} [authorize URL, stored transaction] */
    private function startLogin(string $returnTo = '/dashboard'): array
    {
        $response = $this->get('/auth/login?returnTo=' . rawurlencode($returnTo));
        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $tx = session(SSOJetAuth::TRANSACTION_KEY);
        self::assertIsArray($tx);

        return [$location, $tx];
    }

    /** @param array<string, mixed> $tx */
    private function issueTokensFor(array $tx): void
    {
        $this->idp->tokenResponse = [
            'access_token' => 'at_1', 'refresh_token' => 'rt_1', 'expires_in' => 3600,
            'id_token' => $this->idp->idToken(['nonce' => $tx['nonce']]),
        ];
    }

    public function testLoginRedirectsToSsojetAndStoresTransaction(): void
    {
        [$location, $tx] = $this->startLogin('/dashboard?x=1');

        self::assertStringStartsWith('https://acme.auth.ssojet.test/authorize?', $location);
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $q);
        self::assertSame($tx['state'], $q['state']);
        self::assertSame($tx['nonce'], $q['nonce']);
        self::assertSame('S256', $q['code_challenge_method']);
        self::assertSame('/dashboard?x=1', $tx['return_to']);
    }

    public function testLoginNeutralisesOffsiteReturnTo(): void
    {
        [, $tx] = $this->startLogin('//evil.example/phish');
        self::assertSame('/', $tx['return_to']);
    }

    public function testLoginIgnoresSnakeCaseReturnTo(): void
    {
        $this->get('/auth/login?return_to=' . rawurlencode('/dashboard'))->assertRedirect();
        $tx = session(SSOJetAuth::TRANSACTION_KEY);
        self::assertIsArray($tx);
        self::assertSame('/', $tx['return_to']);
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function forwardedLoginParams(): iterable
    {
        yield 'connection_id' => ['connection_id', 'conn_123'];
        yield 'connection' => ['connection', 'okta'];
        yield 'organization' => ['organization', 'org_456'];
        yield 'login_hint' => ['login_hint', 'ada@example.com'];
        yield 'prompt' => ['prompt', 'login'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('forwardedLoginParams')]
    public function testLoginForwardsAllowedParam(string $name, string $value): void
    {
        $location = (string) $this->get('/auth/login?' . $name . '=' . rawurlencode($value))->headers->get('Location');
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $q);
        self::assertSame($value, $q[$name]);
    }

    public function testLoginForwardsAllAllowedParamsTogether(): void
    {
        $location = (string) $this->get('/auth/login?connection_id=c1&connection=okta&organization=o1&login_hint=a%40b.example&prompt=login')
            ->headers->get('Location');
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $q);
        self::assertSame(['c1', 'okta', 'o1', 'a@b.example', 'login'], [$q['connection_id'], $q['connection'], $q['organization'], $q['login_hint'], $q['prompt']]);
    }

    public function testLoginDropsUnknownAndReservedParams(): void
    {
        $location = (string) $this->get('/auth/login?foo=bar&acr_values=x&redirect_uri=' . rawurlencode('https://evil.example/cb') . '&state=forged&returnTo=/x')
            ->headers->get('Location');
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $q);
        self::assertArrayNotHasKey('foo', $q);
        self::assertArrayNotHasKey('acr_values', $q);
        self::assertArrayNotHasKey('returnTo', $q);
        self::assertSame('https://app.example.com/auth/callback', $q['redirect_uri']);
        self::assertNotSame('forged', $q['state']);
    }

    public function testLoginDropsEmptyAndArrayParams(): void
    {
        $location = (string) $this->get('/auth/login?login_hint=&connection[]=a&prompt=login')->headers->get('Location');
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $q);
        self::assertArrayNotHasKey('login_hint', $q);
        self::assertArrayNotHasKey('connection', $q);
        self::assertSame('login', $q['prompt']);
    }

    public function testLoginUrlEncodesForwardedValues(): void
    {
        $hint = 'a+b&prompt=none @example.com';
        $location = (string) $this->get('/auth/login?login_hint=' . rawurlencode($hint))->headers->get('Location');
        self::assertStringContainsString('login_hint=' . rawurlencode($hint), $location);
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $q);
        self::assertSame($hint, $q['login_hint']);
        self::assertArrayNotHasKey('prompt', $q);
    }

    public function testCallbackSignsInRegeneratesSessionAndRedirects(): void
    {
        [, $tx] = $this->startLogin('/dashboard');
        $this->issueTokensFor($tx);
        $sessionIdBefore = session()->getId();
        $csrfBefore = session()->token();

        $response = $this->get('/auth/callback?code=c1&state=' . $tx['state']);

        $response->assertRedirect('/dashboard');
        self::assertNotSame($sessionIdBefore, session()->getId(), 'session id regenerated (fixation)');
        self::assertNotSame($csrfBefore, session()->token(), 'CSRF token regenerated');
        self::assertNull(session(SSOJetAuth::TRANSACTION_KEY), 'transaction is single-use');
        $stored = session(SSOJetAuth::SESSION_KEY);
        self::assertIsArray($stored);
        self::assertSame('user_1', $stored['claims']['sub']);
        self::assertSame('at_1', $stored['tokens']['access_token']);
    }

    public function testCallbackWithForgedStateFails(): void
    {
        $this->startLogin();
        $this->get('/auth/callback?code=c1&state=forged')
            ->assertStatus(400)
            ->assertSee('Sign-in could not be completed');
        self::assertNull(session(SSOJetAuth::SESSION_KEY));
        self::assertNull(session(SSOJetAuth::TRANSACTION_KEY), 'a failed attempt also consumes the transaction');
    }

    public function testCallbackWithoutLoginInProgressFails(): void
    {
        $this->get('/auth/callback?code=c1&state=x')->assertStatus(400);
    }

    public function testCallbackCannotBeReplayed(): void
    {
        [, $tx] = $this->startLogin();
        $this->issueTokensFor($tx);
        $url = '/auth/callback?code=c1&state=' . $tx['state'];
        $this->get($url)->assertRedirect('/dashboard');
        $this->get($url)->assertStatus(400);
    }

    public function testCallbackErrorFromProviderDoesNotReflectInput(): void
    {
        $this->startLogin();
        $this->get('/auth/callback?error=access_denied&error_description=' . rawurlencode('<script>alert(1)</script>'))
            ->assertStatus(400)
            ->assertDontSee('<script>', false);
    }

    public function testLogoutRequiresPost(): void
    {
        $this->get('/auth/logout')->assertStatus(405);
    }

    public function testLogoutClearsSessionAndRedirectsHome(): void
    {
        $this->signIn();
        $this->post('/auth/logout')->assertRedirect('/');
        self::assertNull(session(SSOJetAuth::SESSION_KEY));
    }

    public function testLogoutHonoursSameOriginReturnTo(): void
    {
        $this->signIn();
        $this->post('/auth/logout?returnTo=' . rawurlencode('/goodbye'))->assertRedirect('/goodbye');
    }

    public function testLogoutNeutralisesOffsiteReturnTo(): void
    {
        $this->signIn();
        $this->post('/auth/logout?returnTo=' . rawurlencode('https://evil.example/'))->assertRedirect('/');
        $this->signIn();
        $this->post('/auth/logout', ['returnTo' => '//evil.example'])->assertRedirect('/');
    }

    public function testLogoutRedirectsToSsojetWhenSupported(): void
    {
        $this->idp->discoveryOverrides = ['end_session_endpoint' => 'https://acme.auth.ssojet.test/logout'];
        $this->signIn();
        $location = (string) $this->post('/auth/logout')->headers->get('Location');
        self::assertStringStartsWith('https://acme.auth.ssojet.test/logout?client_id=client_abc&id_token_hint=', $location);
    }

    public function testLogoutIsCsrfProtected(): void
    {
        $this->signIn();
        // Laravel skips CSRF checks while running unit tests; leave that mode.
        $this->app['env'] = 'production';

        $this->post('/auth/logout')->assertStatus(419);
        self::assertNotNull(session(SSOJetAuth::SESSION_KEY), 'still signed in');

        $token = session()->token();
        $this->post('/auth/logout', ['_token' => $token])->assertRedirect('/');
        self::assertNull(session(SSOJetAuth::SESSION_KEY));
    }

    public function testMiddlewareRedirectsGuestsToLoginWithReturnTo(): void
    {
        $this->get('/dashboard?tab=2')->assertRedirect('/auth/login?returnTo=' . rawurlencode('/dashboard?tab=2'));
    }

    public function testMiddlewareAnswersJsonGuestsWith401(): void
    {
        $this->getJson('/dashboard')->assertStatus(401);
    }

    public function testMiddlewareLetsSignedInUsersThrough(): void
    {
        $this->signIn();
        $this->get('/dashboard')->assertOk()->assertExactJson(['sub' => 'user_1', 'facade' => 'ada@example.com']);
    }

    public function testMiddlewareRefreshesExpiredAccessToken(): void
    {
        $this->signIn(expiresAt: time() - 10);
        $this->idp->tokenResponse = ['access_token' => 'at_new', 'expires_in' => 3600];

        $this->get('/dashboard')->assertOk();

        $stored = session(SSOJetAuth::SESSION_KEY);
        self::assertIsArray($stored);
        self::assertSame('at_new', $stored['tokens']['access_token']);
        self::assertSame('rt_1', $stored['tokens']['refresh_token']);
        self::assertSame('id_tok', $stored['tokens']['id_token']);
    }

    public function testMiddlewareSignsOutWhenRefreshFails(): void
    {
        $this->signIn(expiresAt: time() - 10);
        $this->idp->tokenStatus = 400;
        $this->idp->tokenResponse = ['error' => 'invalid_grant'];

        $this->get('/dashboard')->assertRedirect();
        self::assertNull(session(SSOJetAuth::SESSION_KEY));
    }

    public function testMiddlewareSignsOutWhenExpiredWithoutRefreshToken(): void
    {
        $this->signIn(expiresAt: time() - 10, refresh: null);
        $this->get('/dashboard')->assertRedirect();
    }

    public function testMiddlewareRespectsRefreshDisabled(): void
    {
        config(['ssojet.refresh_tokens' => false]);
        $this->signIn(expiresAt: time() - 10);
        $this->get('/dashboard')->assertRedirect();
        self::assertSame(0, $this->idp->count('/oauth2/token'));
    }

    public function testFacadeAndAuthHelpers(): void
    {
        $auth = $this->app->make(SSOJetAuth::class);
        self::assertFalse(\SSOJet\Laravel\Facades\SSOJet::check());
        self::assertNull($auth->accessToken());
        $this->signIn();
        self::assertTrue(\SSOJet\Laravel\Facades\SSOJet::check());
        self::assertSame('at_1', \SSOJet\Laravel\Facades\SSOJet::accessToken());
        self::assertSame($this->app->make(\SSOJet\SSOJetClient::class), $auth->client());
        self::assertInstanceOf(\SSOJet\Management\ManagementClient::class, $auth->management());
    }

    private function signIn(?int $expiresAt = null, ?string $refresh = 'rt_1'): void
    {
        $this->app->make(SSOJetAuth::class)->store(
            ['sub' => 'user_1', 'email' => 'ada@example.com'],
            new TokenSet('at_1', $expiresAt ?? time() + 3600, $refresh, 'id_tok'),
        );
    }
}
