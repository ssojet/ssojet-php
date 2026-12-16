<?php

declare(strict_types=1);

namespace SSOJet;

use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\SimpleCache\CacheInterface;
use SSOJet\Exception\ApiException;
use SSOJet\Exception\CallbackException;
use SSOJet\Exception\TokenException;
use SSOJet\Http\HttpTransport;
use SSOJet\Http\RealSleeper;
use SSOJet\Http\RetryPolicy;
use SSOJet\Http\Sleeper;
use SSOJet\Oidc\AuthorizationRequest;
use SSOJet\Oidc\CallbackResult;
use SSOJet\Oidc\ClientConfig;
use SSOJet\Oidc\Discovery;
use SSOJet\Oidc\IdTokenVerifier;
use SSOJet\Oidc\JwksProvider;
use SSOJet\Oidc\Pkce;
use SSOJet\Oidc\ProviderMetadata;
use SSOJet\Oidc\TokenSet;
use SSOJet\Oidc\Transaction;
use SSOJet\Support\Base64Url;
use SSOJet\Support\Cache;
use SSOJet\Support\ReturnTo;
use SSOJet\Support\SystemClock;

/**
 * Sign users in with SSOJet (OpenID Connect, authorization code flow + PKCE).
 *
 * ```php
 * $ssojet = new SSOJetClient([
 *     'domain'        => 'acme.auth.ssojet.com',
 *     'client_id'     => getenv('SSOJET_CLIENT_ID'),
 *     'client_secret' => getenv('SSOJET_CLIENT_SECRET'),
 *     'redirect_uri'  => 'https://app.example.com/auth/callback',
 * ]);
 * ```
 *
 * Pass a PSR-16 cache to share discovery and signing keys between requests;
 * without one, they are fetched once per process.
 */
final class SSOJetClient
{
    public readonly ClientConfig $config;
    private readonly HttpTransport $http;
    private readonly ClockInterface $clock;
    private readonly Discovery $discovery;
    private readonly IdTokenVerifier $verifier;

    /**
     * @param array<string, mixed>|ClientConfig $config see {@see ClientConfig}
     */
    public function __construct(
        array|ClientConfig $config,
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
        ?CacheInterface $cache = null,
        ?ClockInterface $clock = null,
        ?RetryPolicy $retryPolicy = null,
        ?Sleeper $sleeper = null,
    ) {
        $this->config = $config instanceof ClientConfig ? $config : ClientConfig::fromArray($config);
        $this->clock = $clock ?? new SystemClock();
        $this->http = new HttpTransport(
            $httpClient,
            $requestFactory,
            $streamFactory,
            $retryPolicy ?? new RetryPolicy(),
            $sleeper ?? new RealSleeper(),
            $this->clock,
        );
        $store = new Cache($cache, $this->clock);
        $this->discovery = new Discovery($this->http, $store, $this->config->issuer, $this->config->discoveryTtl);
        $this->verifier = new IdTokenVerifier(
            new JwksProvider($this->http, $store, $this->config->jwksTtl, $this->config->jwksRefetchCooldown),
            $this->clock,
            $this->config->clientId,
            $this->config->idTokenSigningAlgs,
            $this->config->leeway,
        );
    }

    public function metadata(): ProviderMetadata
    {
        return $this->discovery->metadata();
    }

    /**
     * Starts a login. Redirect to `$request->url` and store
     * `$request->transaction->toArray()` in the server-side session.
     *
     * @param string|null           $returnTo            same-origin path to return to after login; anything else becomes `/`
     * @param array<string, string> $authorizationParams extra parameters, e.g. `connection`, `organization`, `login_hint`, `prompt`
     */
    public function createAuthorizationRequest(?string $returnTo = null, array $authorizationParams = []): AuthorizationRequest
    {
        $meta = $this->metadata();
        $verifier = Pkce::verifier();
        $tx = new Transaction(
            state: Base64Url::random(32),
            nonce: Base64Url::random(32),
            codeVerifier: $verifier,
            redirectUri: $this->config->redirectUri,
            returnTo: ReturnTo::sanitize($returnTo),
            createdAt: $this->clock->now()->getTimestamp(),
        );

        $extra = array_merge(
            $this->config->authorizationParams,
            ClientConfig::stringMap($authorizationParams, 'authorizationParams'),
        );
        $params = array_merge($extra, [
            'response_type' => 'code',
            'client_id' => $this->config->clientId,
            'redirect_uri' => $tx->redirectUri,
            'scope' => $this->config->scope,
            'state' => $tx->state,
            'nonce' => $tx->nonce,
            'code_challenge' => Pkce::challenge($verifier),
            'code_challenge_method' => 'S256',
        ]);

        $sep = str_contains($meta->authorizationEndpoint, '?') ? '&' : '?';
        $url = $meta->authorizationEndpoint . $sep . http_build_query($params, '', '&', \PHP_QUERY_RFC3986);

        return new AuthorizationRequest($url, $tx);
    }

    /**
     * Completes a login from the callback's query parameters.
     *
     * Checks, in order: an error from SSOJet, the transaction's age, `state`
     * (constant-time), the RFC 9207 `iss` parameter when present, and the
     * presence of `code`. Only then is the code exchanged and the ID token
     * verified, including its nonce.
     *
     * The transaction must be removed from the session before or right after
     * this call, whatever the outcome: it is single-use.
     *
     * @param array<string, mixed> $query typically `$_GET`
     */
    public function handleCallback(array $query, Transaction $transaction): CallbackResult
    {
        $error = self::queryString($query, 'error');
        if ($error !== null) {
            $description = self::queryString($query, 'error_description');
            $safe = preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $error) === 1 ? $error : 'unknown_error';

            throw new CallbackException(sprintf('SSOJet returned the error "%s"', $safe), $error, $description);
        }

        $now = $this->clock->now()->getTimestamp();
        if ($transaction->createdAt + $this->config->transactionTtl < $now) {
            throw new CallbackException('The login attempt has expired; start again');
        }

        $state = self::queryString($query, 'state');
        if ($state === null || !hash_equals($transaction->state, $state)) {
            throw new CallbackException('The state parameter does not match the login request; the callback may be forged');
        }

        $meta = $this->metadata();
        $iss = self::queryString($query, 'iss');
        if ($iss !== null && $iss !== $meta->issuer) {
            throw new CallbackException('The iss parameter does not match the provider (RFC 9207)');
        }

        $code = self::queryString($query, 'code')
            ?? throw new CallbackException('The callback has no authorization code');

        $tokens = $this->exchangeCode($code, $transaction->codeVerifier, $transaction->redirectUri);
        if ($tokens->idToken === null) {
            throw new TokenException('The token response has no id_token; make sure the "openid" scope is granted');
        }
        $claims = $this->verifier->verify($tokens->idToken, $meta, $transaction->nonce);

        return new CallbackResult($claims, $tokens, $transaction->returnTo);
    }

    /** Exchanges an authorization code. Prefer {@see handleCallback()}, which also validates the callback. */
    public function exchangeCode(string $code, string $codeVerifier, ?string $redirectUri = null): TokenSet
    {
        return $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri ?? $this->config->redirectUri,
            'code_verifier' => $codeVerifier,
        ]);
    }

    /**
     * Uses a refresh token. When SSOJet does not rotate it, the old refresh
     * token is kept in the result. A returned ID token is verified (no nonce).
     */
    public function refreshTokens(string $refreshToken): TokenSet
    {
        $tokens = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]);
        if ($tokens->idToken !== null) {
            $this->verifier->verify($tokens->idToken, $this->metadata());
        }

        return new TokenSet(
            $tokens->accessToken,
            $tokens->expiresAt,
            $tokens->refreshToken ?? $refreshToken,
            $tokens->idToken,
            $tokens->tokenType,
            $tokens->scope,
        );
    }

    /**
     * Verifies an ID token and returns its claims.
     *
     * @return array<string, mixed>
     */
    public function verifyIdToken(string $idToken, ?string $expectedNonce = null): array
    {
        return $this->verifier->verify($idToken, $this->metadata(), $expectedNonce);
    }

    /**
     * The URL to end the SSOJet session, or null when SSOJet advertises no
     * `end_session_endpoint` (the case today). Either way, clear the local
     * session first. Because this reads discovery at runtime, RP-initiated
     * logout starts working without an SDK release once SSOJet ships it.
     */
    public function getLogoutUrl(?string $idTokenHint = null, ?string $postLogoutRedirectUri = null, ?string $state = null): ?string
    {
        $endpoint = $this->metadata()->endSessionEndpoint;
        if ($endpoint === null) {
            return null;
        }
        $redirect = $postLogoutRedirectUri ?? $this->config->postLogoutRedirectUri;
        $params = array_filter([
            'client_id' => $this->config->clientId,
            'id_token_hint' => $idTokenHint,
            'post_logout_redirect_uri' => $redirect,
            'state' => $state,
        ], static fn (?string $v): bool => $v !== null && $v !== '');
        $sep = str_contains($endpoint, '?') ? '&' : '?';

        return $endpoint . $sep . http_build_query($params, '', '&', \PHP_QUERY_RFC3986);
    }

    /**
     * Calls the userinfo endpoint. When `$expectedSub` is given (pass the ID
     * token's `sub`), a response for a different user is rejected, as OIDC Core §5.3.4 requires.
     *
     * @return array<string, mixed>
     */
    public function getUserInfo(string $accessToken, ?string $expectedSub = null): array
    {
        $endpoint = $this->metadata()->userinfoEndpoint
            ?? throw new TokenException('SSOJet does not advertise a userinfo endpoint');
        $response = $this->http->send(fn () => $this->http->createRequest('GET', $endpoint, [
            'Authorization' => 'Bearer ' . $accessToken,
        ]));
        if ($response->getStatusCode() !== 200) {
            throw new TokenException(sprintf('Userinfo request failed with HTTP %d', $response->getStatusCode()));
        }
        $data = HttpTransport::decodeJson($response) ?? throw new TokenException('Userinfo response is not a JSON object');
        if ($expectedSub !== null && ($data['sub'] ?? null) !== $expectedSub) {
            throw new TokenException('Userinfo "sub" does not match the signed-in user');
        }

        return $data;
    }

    /**
     * @param array<string, string> $params
     */
    private function tokenRequest(array $params): TokenSet
    {
        $endpoint = $this->metadata()->tokenEndpoint;
        $body = http_build_query($params, '', '&', \PHP_QUERY_RFC1738);
        // client_secret_basic. SSOJet does not form-decode the Basic value,
        // so the credentials are not URL-encoded first (SSOJet IDs and secrets are URL-safe).
        $basic = base64_encode($this->config->clientId . ':' . $this->config->clientSecret);

        try {
            // Never retried on 5xx: an authorization code is single-use.
            $response = $this->http->send(fn () => $this->http->createRequest('POST', $endpoint, [
                'Authorization' => 'Basic ' . $basic,
                // SSOJet matches this exactly: no charset parameter.
                'Content-Type' => 'application/x-www-form-urlencoded',
            ], $body), false);
        } catch (ApiException $e) {
            throw new TokenException('Could not reach the token endpoint', null, $e);
        }

        $data = HttpTransport::decodeJson($response);
        if ($response->getStatusCode() !== 200 || $data === null || isset($data['error'])) {
            $error = isset($data['error']) && \is_string($data['error']) ? $data['error'] : null;
            $safe = $error !== null && preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $error) === 1 ? $error : null;

            throw new TokenException(
                sprintf('Token request failed with HTTP %d%s', $response->getStatusCode(), $safe !== null ? ' (' . $safe . ')' : ''),
                $error,
            );
        }

        $access = $data['access_token'] ?? null;
        if (!\is_string($access) || $access === '') {
            throw new TokenException('The token response has no access_token');
        }
        $expiresIn = isset($data['expires_in']) && is_numeric($data['expires_in']) && (int) $data['expires_in'] > 0
            ? (int) $data['expires_in'] : 3600;
        $str = static fn (string $k): ?string => isset($data[$k]) && \is_string($data[$k]) && $data[$k] !== '' ? $data[$k] : null;

        return new TokenSet(
            accessToken: $access,
            expiresAt: $this->clock->now()->getTimestamp() + $expiresIn,
            refreshToken: $str('refresh_token'),
            idToken: $str('id_token'),
            tokenType: $str('token_type') ?? 'Bearer',
            scope: $str('scope'),
        );
    }

    /** @param array<string, mixed> $query */
    private static function queryString(array $query, string $key): ?string
    {
        $v = $query[$key] ?? null;

        return \is_string($v) && $v !== '' ? $v : null;
    }
}
