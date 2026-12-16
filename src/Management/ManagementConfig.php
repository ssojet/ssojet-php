<?php

declare(strict_types=1);

namespace SSOJet\Management;

use SSOJet\Exception\ConfigurationException;
use SSOJet\Oidc\ClientConfig;

/**
 * - `client_id`, `client_secret` (required): a machine-to-machine application
 * - `api_url`: default `https://api.ssojet.com/api/v1`
 * - `scope`: one of sys_owner (default), sys_admin, owner, admin, read, write
 * - `token_refresh_margin`: renew the token this many seconds before it expires (default 60)
 */
final class ManagementConfig
{
    public const DEFAULT_API_URL = 'https://api.ssojet.com/api/v1';
    public const SCOPES = ['sys_owner', 'sys_admin', 'owner', 'admin', 'read', 'write'];

    private function __construct(
        public readonly string $clientId,
        #[\SensitiveParameter]
        public readonly string $clientSecret,
        public readonly string $apiUrl,
        public readonly string $scope,
        public readonly int $tokenRefreshMargin,
    ) {
    }

    /** @param array<string, mixed> $options */
    public static function fromArray(array $options): self
    {
        $clientId = $options['client_id'] ?? null;
        $secret = $options['client_secret'] ?? null;
        if (!\is_string($clientId) || trim($clientId) === '') {
            throw new ConfigurationException('Missing required configuration: client_id');
        }
        if (!\is_string($secret) || trim($secret) === '') {
            throw new ConfigurationException('Missing required configuration: client_secret');
        }
        $apiUrl = $options['api_url'] ?? self::DEFAULT_API_URL;
        if (!\is_string($apiUrl)) {
            throw new ConfigurationException('api_url must be a string');
        }
        $apiUrl = rtrim(trim($apiUrl), '/');
        ClientConfig::assertSecureUrl($apiUrl, 'api_url');

        $scope = $options['scope'] ?? 'sys_owner';
        if (!\is_string($scope) || !\in_array($scope, self::SCOPES, true)) {
            throw new ConfigurationException('scope must be one of: ' . implode(', ', self::SCOPES));
        }
        $margin = $options['token_refresh_margin'] ?? 60;
        if (!\is_int($margin) || $margin < 0) {
            throw new ConfigurationException('token_refresh_margin must be a non-negative integer');
        }

        return new self(trim($clientId), $secret, $apiUrl, $scope, $margin);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['clientId' => $this->clientId, 'clientSecret' => '***', 'apiUrl' => $this->apiUrl, 'scope' => $this->scope];
    }
}
