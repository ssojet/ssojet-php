<?php

declare(strict_types=1);

namespace SSOJet\Oidc;

use Firebase\JWT\JWK;
use Firebase\JWT\Key;
use SSOJet\Exception\DiscoveryException;
use SSOJet\Exception\SSOJetException;
use SSOJet\Http\HttpTransport;
use SSOJet\Support\Cache;

/**
 * Fetches and caches the provider's signing keys.
 *
 * On an unknown `kid` the verifier asks for one refetch, which happens only if
 * the last fetch is older than the cooldown. Without the cooldown, tokens with
 * random `kid` values would turn this SDK into a request amplifier against SSOJet.
 *
 * @internal
 */
final class JwksProvider
{
    /** Key types that can never yield a symmetric (HS*) key. */
    private const KEY_TYPES = ['RSA', 'EC'];

    /** @var array{keys: array<mixed>, fetched_at: int}|null */
    private ?array $memo = null;

    public function __construct(
        private readonly HttpTransport $http,
        private readonly Cache $cache,
        private readonly int $ttl,
        private readonly int $cooldown,
    ) {
    }

    /**
     * Finds the key for a token header. Returns null when no key matches even
     * after the permitted refetch.
     */
    public function find(string $jwksUri, ?string $kid, string $alg): ?Key
    {
        $key = $this->select($this->load($jwksUri, false), $kid, $alg);
        if ($key !== null) {
            return $key;
        }
        $state = $this->load($jwksUri, false);
        $now = $this->http->clock->now()->getTimestamp();
        if ($now - $state['fetched_at'] < $this->cooldown) {
            return null;
        }

        return $this->select($this->load($jwksUri, true), $kid, $alg);
    }

    /** @return array{keys: array<mixed>, fetched_at: int} */
    private function load(string $jwksUri, bool $refresh): array
    {
        $cacheKey = Cache::key('jwks', $jwksUri);
        if (!$refresh) {
            if ($this->memo !== null) {
                return $this->memo;
            }
            $cached = $this->cache->get($cacheKey);
            if (\is_array($cached) && isset($cached['keys'], $cached['fetched_at']) && \is_array($cached['keys']) && \is_int($cached['fetched_at'])) {
                return $this->memo = ['keys' => $cached['keys'], 'fetched_at' => $cached['fetched_at']];
            }
        }

        try {
            $response = $this->http->send(fn () => $this->http->createRequest('GET', $jwksUri));
        } catch (SSOJetException $e) {
            throw new DiscoveryException('Could not reach the JWKS endpoint', 0, $e);
        }
        if ($response->getStatusCode() !== 200) {
            throw new DiscoveryException(sprintf('JWKS request failed with HTTP %d', $response->getStatusCode()));
        }
        $doc = HttpTransport::decodeJson($response);
        if ($doc === null || !isset($doc['keys']) || !\is_array($doc['keys'])) {
            throw new DiscoveryException('JWKS document has no "keys" array');
        }
        $state = ['keys' => $doc['keys'], 'fetched_at' => $this->http->clock->now()->getTimestamp()];
        $this->cache->set($cacheKey, $state, $this->ttl);

        return $this->memo = $state;
    }

    /** @param array{keys: array<mixed>, fetched_at: int} $state */
    private function select(array $state, ?string $kid, string $alg): ?Key
    {
        $candidates = [];
        foreach ($state['keys'] as $jwk) {
            if (!\is_array($jwk) || !\in_array($jwk['kty'] ?? null, self::KEY_TYPES, true)) {
                continue;
            }
            if (isset($jwk['use']) && $jwk['use'] !== 'sig') {
                continue;
            }
            if (isset($jwk['alg']) && $jwk['alg'] !== $alg) {
                continue;
            }
            if ($kid !== null && ($jwk['kid'] ?? null) !== $kid) {
                continue;
            }
            $candidates[] = $jwk;
        }
        // Without a kid, only an unambiguous single key may be used.
        if ($candidates === [] || ($kid === null && \count($candidates) !== 1)) {
            return null;
        }
        try {
            /** @var array<string, mixed> $jwk */
            $jwk = $candidates[0];
            $jwk['alg'] = $alg;

            return JWK::parseKey($jwk, $alg);
        } catch (\Throwable) {
            return null;
        }
    }
}
