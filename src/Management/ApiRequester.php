<?php

declare(strict_types=1);

namespace SSOJet\Management;

use SSOJet\Exception\ApiException;
use SSOJet\Exception\ConfigurationException;
use SSOJet\Http\ErrorFactory;
use SSOJet\Http\HttpTransport;
use SSOJet\Support\Cache;

/**
 * Authenticated JSON requests to the Management API.
 *
 * The client-credentials token is cached (in the PSR-16 cache when one is
 * given, so it is shared between requests) and renewed `token_refresh_margin`
 * seconds before it expires. If SSOJet rejects a token as invalid anyway, a
 * new one is fetched and the request is retried once.
 *
 * @internal
 */
final class ApiRequester
{
    /** error_code values meaning the token itself is bad or expired. */
    private const TOKEN_ERROR_CODES = [1003, 1028, 2001];

    private ?string $token = null;
    private int $tokenExpiresAt = 0;

    public function __construct(
        private readonly HttpTransport $http,
        private readonly Cache $cache,
        private readonly ManagementConfig $config,
    ) {
    }

    /**
     * Builds a path, percent-encoding every dynamic segment.
     */
    public static function path(string $template, string ...$segments): string
    {
        foreach ($segments as $segment) {
            if ($segment === '') {
                throw new ConfigurationException('Resource IDs must not be empty');
            }
        }

        return vsprintf($template, array_map('rawurlencode', $segments));
    }

    /**
     * @param array<string, mixed> $query null and '' values are dropped; lists repeat the key
     * @param array<mixed>|null    $body  sent as JSON; null values are dropped
     *
     * @return array<string, mixed>
     */
    public function request(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $query = ['client_id' => $this->config->clientId] + $query;
        $url = $this->config->apiUrl . $path . '?' . self::buildQuery($query);
        $json = null;
        if ($body !== null) {
            $json = json_encode(self::stripNulls($body), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);
            if ($body === []) {
                $json = '{}';
            }
        }

        $context = $method . ' ' . $path;
        for ($renewed = false;; $renewed = true) {
            $token = $this->accessToken($renewed);
            $response = $this->http->send(function () use ($method, $url, $json, $token) {
                $headers = ['Authorization' => 'Bearer ' . $token];
                if ($json !== null) {
                    // SSOJet reads a body only with exactly this content type.
                    $headers['Content-Type'] = 'application/json';
                }

                return $this->http->createRequest($method, $url, $headers, $json);
            });
            $status = $response->getStatusCode();
            if ($status >= 200 && $status < 300) {
                return HttpTransport::decodeJson($response) ?? [];
            }
            if ($status === 401 && !$renewed) {
                $data = HttpTransport::decodeJson($response) ?? [];
                $code = isset($data['error_code']) && is_numeric($data['error_code']) ? (int) $data['error_code'] : 0;
                if (\in_array($code, self::TOKEN_ERROR_CODES, true)) {
                    $this->forgetToken();
                    continue;
                }
            }

            throw ErrorFactory::fromResponse($response, $context, $this->http->clock->now()->getTimestamp());
        }
    }

    /**
     * @param array<string, mixed> $query
     */
    public static function buildQuery(array $query): string
    {
        $parts = [];
        foreach ($query as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $values = \is_array($value) ? $value : [$value];
            foreach ($values as $v) {
                if ($v instanceof \DateTimeInterface) {
                    $v = $v->format(\DATE_RFC3339);
                } elseif (\is_bool($v)) {
                    $v = $v ? 'true' : 'false';
                } elseif (!\is_scalar($v)) {
                    throw new ConfigurationException(sprintf('Query parameter "%s" must be a scalar or a list of scalars', $key));
                }
                $parts[] = http_build_query([$key => (string) $v], '', '&', \PHP_QUERY_RFC3986);
            }
        }

        return implode('&', $parts);
    }

    private function accessToken(bool $forceNew): string
    {
        $now = $this->http->clock->now()->getTimestamp();
        $margin = $this->config->tokenRefreshMargin;
        $cacheKey = $this->cacheKey();
        if (!$forceNew) {
            if ($this->token !== null && $this->tokenExpiresAt - $margin > $now) {
                return $this->token;
            }
            $cached = $this->cache->get($cacheKey);
            if (\is_array($cached) && \is_string($cached['token'] ?? null) && \is_int($cached['expires_at'] ?? null)
                && $cached['expires_at'] - $margin > $now) {
                $this->token = $cached['token'];
                $this->tokenExpiresAt = $cached['expires_at'];

                return $this->token;
            }
        }

        $body = json_encode([
            'grant_type' => 'client_credentials',
            'client_id' => $this->config->clientId,
            'client_secret' => $this->config->clientSecret,
            'scope' => $this->config->scope,
        ], \JSON_THROW_ON_ERROR);
        $response = $this->http->send(fn () => $this->http->createRequest('POST', $this->config->apiUrl . '/oauth2/token', [
            'Content-Type' => 'application/json',
        ], $body), true);
        $data = HttpTransport::decodeJson($response) ?? [];
        $token = $data['access_token'] ?? null;
        if ($response->getStatusCode() !== 200 || !\is_string($token) || $token === '') {
            if ($response->getStatusCode() === 200) {
                throw new ApiException('Management token response had no access_token', 200);
            }

            throw ErrorFactory::fromResponse($response, 'Management token request', $now);
        }
        $expiresIn = isset($data['expires_in']) && is_numeric($data['expires_in']) && (int) $data['expires_in'] > 0
            ? (int) $data['expires_in'] : 3600;
        $this->token = $token;
        $this->tokenExpiresAt = $now + $expiresIn;
        $this->cache->set($cacheKey, ['token' => $token, 'expires_at' => $this->tokenExpiresAt], $expiresIn);

        return $token;
    }

    private function forgetToken(): void
    {
        $this->token = null;
        $this->tokenExpiresAt = 0;
        $this->cache->delete($this->cacheKey());
    }

    private function cacheKey(): string
    {
        return Cache::key('mgmt-token', $this->config->apiUrl, $this->config->clientId, $this->config->scope);
    }

    /**
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private static function stripNulls(array $value): array
    {
        $out = [];
        foreach ($value as $k => $v) {
            if ($v === null) {
                continue;
            }
            $out[$k] = \is_array($v) && $v !== [] ? self::stripNulls($v) : $v;
        }

        return array_is_list($value) ? array_values($out) : $out;
    }
}
