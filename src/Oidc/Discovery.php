<?php

declare(strict_types=1);

namespace SSOJet\Oidc;

use SSOJet\Exception\ConfigurationException;
use SSOJet\Exception\DiscoveryException;
use SSOJet\Exception\SSOJetException;
use SSOJet\Http\HttpTransport;
use SSOJet\Support\Cache;

/**
 * Fetches and caches the OpenID Connect discovery document.
 *
 * @internal
 */
final class Discovery
{
    private const REQUIRED = ['issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri'];

    private ?ProviderMetadata $memo = null;

    public function __construct(
        private readonly HttpTransport $http,
        private readonly Cache $cache,
        private readonly string $issuer,
        private readonly int $ttl,
    ) {
    }

    public function metadata(): ProviderMetadata
    {
        if ($this->memo !== null) {
            return $this->memo;
        }
        $key = Cache::key('discovery', $this->issuer);
        $cached = $this->cache->get($key);
        $doc = \is_array($cached) ? $cached : null;
        if ($doc === null) {
            $doc = $this->fetch();
            $this->cache->set($key, $doc, $this->ttl);
        }

        return $this->memo = $this->parse($doc);
    }

    /** @return array<string, mixed> */
    private function fetch(): array
    {
        $url = rtrim($this->issuer, '/') . '/.well-known/openid-configuration';
        try {
            $response = $this->http->send(fn () => $this->http->createRequest('GET', $url));
        } catch (SSOJetException $e) {
            throw new DiscoveryException('Could not reach the discovery document at ' . $url, 0, $e);
        }
        if ($response->getStatusCode() !== 200) {
            throw new DiscoveryException(sprintf('Discovery request to %s failed with HTTP %d', $url, $response->getStatusCode()));
        }

        return HttpTransport::decodeJson($response)
            ?? throw new DiscoveryException('Discovery document at ' . $url . ' is not a JSON object');
    }

    /** @param array<mixed> $doc */
    private function parse(array $doc): ProviderMetadata
    {
        foreach (self::REQUIRED as $field) {
            if (!isset($doc[$field]) || !\is_string($doc[$field]) || $doc[$field] === '') {
                throw new DiscoveryException(sprintf('Discovery document is missing "%s"', $field));
            }
        }
        /** @var array{issuer: string, authorization_endpoint: string, token_endpoint: string, jwks_uri: string} $doc */

        $issuer = $doc['issuer'];

        // OIDC Discovery 1.0 §4.3: the issuer must be the one we asked for.
        // A trailing slash difference is tolerated; the document's exact value
        // is then what ID tokens are checked against.
        if (rtrim($issuer, '/') !== rtrim($this->issuer, '/')) {
            throw new DiscoveryException(sprintf(
                'Discovery issuer "%s" does not match the configured issuer "%s"',
                $issuer,
                $this->issuer,
            ));
        }

        $endpoints = [];
        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri', 'userinfo_endpoint', 'end_session_endpoint'] as $field) {
            $value = $doc[$field] ?? null;
            if (!\is_string($value) || $value === '') {
                $endpoints[$field] = null;
                continue;
            }
            try {
                ClientConfig::assertSecureUrl($value, $field);
            } catch (ConfigurationException $e) {
                throw new DiscoveryException(sprintf('Discovery %s must be an https URL', $field), 0, $e);
            }
            $endpoints[$field] = $value;
        }

        /** @var array<string, mixed> $doc */
        return new ProviderMetadata(
            issuer: $issuer,
            authorizationEndpoint: (string) $endpoints['authorization_endpoint'],
            tokenEndpoint: (string) $endpoints['token_endpoint'],
            jwksUri: (string) $endpoints['jwks_uri'],
            userinfoEndpoint: $endpoints['userinfo_endpoint'],
            endSessionEndpoint: $endpoints['end_session_endpoint'],
            raw: $doc,
        );
    }
}
