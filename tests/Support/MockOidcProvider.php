<?php

declare(strict_types=1);

namespace SSOJet\Tests\Support;

use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * An in-process OpenID provider: discovery, JWKS, token and userinfo
 * endpoints, backed by freshly generated RSA keys. No network.
 */
final class MockOidcProvider
{
    public const ISSUER = 'https://acme.auth.ssojet.test/';
    public const CLIENT_ID = 'client_abc';
    public const CLIENT_SECRET = 'secret_xyz';

    /** @var array<string, \OpenSSLAsymmetricKey> kid => private key */
    public array $keys = [];

    /** kids currently published in the JWKS */
    /** @var list<string> */
    public array $published = [];

    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var array<string, ResponseInterface> path => canned response */
    public array $overrides = [];

    /** @var list<array<string, mixed>> raw entries appended to the JWKS */
    public array $extraJwks = [];

    /** @var array<string, mixed> */
    public array $discoveryOverrides = [];

    /** @var array<string, mixed>|null next token response body */
    public ?array $tokenResponse = null;
    public int $tokenStatus = 200;

    /** @var array<string, mixed> */
    public array $userinfo = ['sub' => 'user_1', 'email' => 'ada@example.com'];

    public function __construct(public FixedClock $clock = new FixedClock())
    {
        $this->addKey('key-1');
    }

    public function addKey(string $kid, bool $publish = true): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        \assert($key instanceof \OpenSSLAsymmetricKey);
        $this->keys[$kid] = $key;
        if ($publish) {
            $this->published[] = $kid;
        }
    }

    public function client(): Client
    {
        $stack = HandlerStack::create(fn (RequestInterface $r) => Create::promiseFor($this->handle($r)));

        return new Client(['handler' => $stack, 'http_errors' => false]);
    }

    /** @param array<string, mixed> $claims overrides; null values remove a claim */
    public function idToken(array $claims = [], string $kid = 'key-1', ?string $alg = 'RS256', bool $withKid = true): string
    {
        $now = $this->clock->now;
        $payload = array_merge([
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'sub' => 'user_1',
            'email' => 'ada@example.com',
            'iat' => $now,
            'exp' => $now + 3600,
        ], $claims);
        $payload = array_filter($payload, static fn ($v) => $v !== null);

        return JWT::encode($payload, $this->keys[$kid], (string) $alg, $withKid ? $kid : null);
    }

    /** @return array<string, mixed> */
    public function jwk(string $kid): array
    {
        $details = openssl_pkey_get_details($this->keys[$kid]);
        \assert(\is_array($details));
        $b64 = static fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');

        return [
            'kty' => 'RSA', 'kid' => $kid, 'use' => 'sig', 'alg' => 'RS256',
            'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e']),
        ];
    }

    public function publicKeyPem(string $kid = 'key-1'): string
    {
        $details = openssl_pkey_get_details($this->keys[$kid]);
        \assert(\is_array($details));

        return $details['key'];
    }

    public function count(string $pathSuffix): int
    {
        return \count(array_filter($this->requests, static fn (RequestInterface $r) => str_ends_with($r->getUri()->getPath(), $pathSuffix)));
    }

    public function lastRequest(string $pathSuffix): ?RequestInterface
    {
        $found = null;
        foreach ($this->requests as $r) {
            if (str_ends_with($r->getUri()->getPath(), $pathSuffix)) {
                $found = $r;
            }
        }

        return $found;
    }

    private function handle(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $path = $request->getUri()->getPath();
        $base = rtrim(self::ISSUER, '/');
        if (isset($this->overrides[$path])) {
            return $this->overrides[$path];
        }

        return match ($path) {
            '/.well-known/openid-configuration' => $this->json(array_merge([
                'issuer' => self::ISSUER,
                'authorization_endpoint' => $base . '/authorize',
                'token_endpoint' => $base . '/oauth2/token',
                'jwks_uri' => $base . '/.well-known/jwks.json',
                'userinfo_endpoint' => $base . '/userinfo',
                'id_token_signing_alg_values_supported' => ['RS256'],
            ], $this->discoveryOverrides)),
            '/.well-known/jwks.json' => $this->json(['keys' => [...array_map(fn (string $k) => $this->jwk($k), $this->published), ...$this->extraJwks]]),
            '/oauth2/token' => $this->json($this->tokenResponse ?? [
                'access_token' => 'at_1', 'refresh_token' => 'rt_1', 'id_token' => $this->idToken(),
                'token_type' => 'Bearer', 'expires_in' => 3600,
            ], $this->tokenStatus),
            '/userinfo' => $this->json($this->userinfo),
            default => new Response(404),
        };
    }

    /** @param array<mixed> $body */
    private function json(array $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, \JSON_THROW_ON_ERROR));
    }
}
