<?php

declare(strict_types=1);

namespace SSOJet\Oidc;

use SSOJet\Exception\ConfigurationException;

/**
 * Validated configuration for {@see \SSOJet\SSOJetClient}.
 *
 * Build it with {@see ClientConfig::fromArray()}; keys are snake_case:
 *
 * - `domain` (required unless `issuer` is given): tenant host, e.g. `acme.auth.ssojet.com`
 * - `issuer`: full issuer URL, for custom domains or a non-default issuer
 * - `client_id`, `client_secret`, `redirect_uri` (required)
 * - `scope`: default `openid profile email offline_access`
 * - `authorization_params`: extra authorization request parameters (e.g. `connection`, `organization`, `prompt`)
 * - `leeway`: clock tolerance for exp/nbf/iat, seconds, default 60
 * - `id_token_signing_algs`: accepted ID token algorithms, default `['RS256']`
 * - `discovery_ttl`, `jwks_ttl`: cache lifetimes, seconds, default 3600
 * - `jwks_refetch_cooldown`: minimum seconds between JWKS refetches on an unknown `kid`, default 30
 * - `transaction_ttl`: how long a login attempt stays valid, seconds, default 600
 * - `post_logout_redirect_uri`: where SSOJet sends the user after logout
 */
final class ClientConfig
{
    public const DEFAULT_SCOPE = 'openid profile email offline_access';

    /** Only asymmetric algorithms: `none` and HS* can never be enabled. */
    public const SUPPORTED_ALGS = ['RS256', 'RS384', 'RS512', 'ES256', 'ES384'];

    /** Parameters the SDK sets itself; authorization_params may not override them. */
    public const RESERVED_PARAMS = [
        'response_type', 'client_id', 'redirect_uri', 'scope', 'state', 'nonce',
        'code_challenge', 'code_challenge_method',
    ];

    /**
     * @param array<string, string> $authorizationParams
     * @param list<string>          $idTokenSigningAlgs
     */
    private function __construct(
        public readonly string $issuer,
        public readonly string $clientId,
        public readonly string $clientSecret,
        public readonly string $redirectUri,
        public readonly string $scope,
        public readonly array $authorizationParams,
        public readonly int $leeway,
        public readonly array $idTokenSigningAlgs,
        public readonly int $discoveryTtl,
        public readonly int $jwksTtl,
        public readonly int $jwksRefetchCooldown,
        public readonly int $transactionTtl,
        public readonly ?string $postLogoutRedirectUri,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function fromArray(array $options): self
    {
        $issuer = self::optionalString($options, 'issuer');
        if ($issuer === null) {
            $domain = self::optionalString($options, 'domain')
                ?? throw new ConfigurationException('Missing required configuration: domain (or issuer)');
            $domain = rtrim((string) preg_replace('#^https?://#i', '', $domain), '/');
            if ($domain === '' || str_contains($domain, '/')) {
                throw new ConfigurationException('domain must be a host name such as "acme.auth.ssojet.com", without a path');
            }
            $issuer = 'https://' . $domain . '/';
        }
        self::assertSecureUrl($issuer, 'issuer');

        $redirectUri = self::requiredString($options, 'redirect_uri');
        self::assertSecureUrl($redirectUri, 'redirect_uri');

        $params = $options['authorization_params'] ?? [];
        if (!\is_array($params)) {
            throw new ConfigurationException('authorization_params must be an array of strings');
        }
        $authorizationParams = self::stringMap($params, 'authorization_params');

        $algs = $options['id_token_signing_algs'] ?? ['RS256'];
        if (!\is_array($algs) || $algs === []) {
            throw new ConfigurationException('id_token_signing_algs must be a non-empty list');
        }
        $checkedAlgs = [];
        foreach ($algs as $alg) {
            if (!\is_string($alg) || !\in_array($alg, self::SUPPORTED_ALGS, true)) {
                throw new ConfigurationException(sprintf(
                    'Unsupported ID token algorithm; allowed: %s',
                    implode(', ', self::SUPPORTED_ALGS),
                ));
            }
            $checkedAlgs[] = $alg;
        }

        $postLogout = self::optionalString($options, 'post_logout_redirect_uri');
        if ($postLogout !== null) {
            self::assertSecureUrl($postLogout, 'post_logout_redirect_uri');
        }

        return new self(
            issuer: $issuer,
            clientId: self::requiredString($options, 'client_id'),
            clientSecret: self::requiredString($options, 'client_secret'),
            redirectUri: $redirectUri,
            scope: self::optionalString($options, 'scope') ?? self::DEFAULT_SCOPE,
            authorizationParams: $authorizationParams,
            leeway: self::int($options, 'leeway', 60),
            idTokenSigningAlgs: array_values(array_unique($checkedAlgs)),
            discoveryTtl: self::int($options, 'discovery_ttl', 3600),
            jwksTtl: self::int($options, 'jwks_ttl', 3600),
            jwksRefetchCooldown: self::int($options, 'jwks_refetch_cooldown', 30),
            transactionTtl: self::int($options, 'transaction_ttl', 600),
            postLogoutRedirectUri: $postLogout,
        );
    }

    /**
     * Rejects plain http except for localhost, so tokens never cross the network in clear text.
     */
    public static function assertSecureUrl(string $url, string $name): void
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || ($scheme !== 'https' && !($scheme === 'http' && self::isLocalHost($host)))) {
            throw new ConfigurationException(sprintf('%s must be an absolute https URL', $name));
        }
    }

    public static function isLocalHost(string $host): bool
    {
        return \in_array($host, ['localhost', '127.0.0.1', '[::1]'], true) || str_ends_with($host, '.localhost');
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<string, string>
     */
    public static function stringMap(array $values, string $name): array
    {
        $out = [];
        foreach ($values as $k => $v) {
            if (!\is_string($k) || !\is_scalar($v)) {
                throw new ConfigurationException(sprintf('%s must map strings to strings', $name));
            }
            if (\in_array($k, self::RESERVED_PARAMS, true)) {
                throw new ConfigurationException(sprintf('%s may not override the reserved parameter "%s"', $name, $k));
            }
            $out[$k] = (string) $v;
        }

        return $out;
    }

    /** @param array<string, mixed> $o */
    private static function requiredString(array $o, string $key): string
    {
        return self::optionalString($o, $key) ?? throw new ConfigurationException('Missing required configuration: ' . $key);
    }

    /** @param array<string, mixed> $o */
    private static function optionalString(array $o, string $key): ?string
    {
        $v = $o[$key] ?? null;
        if ($v === null) {
            return null;
        }
        if (!\is_string($v)) {
            throw new ConfigurationException(sprintf('%s must be a string', $key));
        }
        $v = trim($v);

        return $v === '' ? null : $v;
    }

    /** @param array<string, mixed> $o */
    private static function int(array $o, string $key, int $default): int
    {
        $v = $o[$key] ?? $default;
        if (!\is_int($v) || $v < 0) {
            throw new ConfigurationException(sprintf('%s must be a non-negative integer', $key));
        }

        return $v;
    }
}
