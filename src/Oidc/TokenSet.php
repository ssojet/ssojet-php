<?php

declare(strict_types=1);

namespace SSOJet\Oidc;

/** Tokens from the token endpoint. `expiresAt` is a Unix timestamp. */
final class TokenSet
{
    public function __construct(
        public readonly string $accessToken,
        public readonly int $expiresAt,
        public readonly ?string $refreshToken = null,
        public readonly ?string $idToken = null,
        public readonly string $tokenType = 'Bearer',
        public readonly ?string $scope = null,
    ) {
    }

    public function isExpired(int $now, int $skew = 60): bool
    {
        return $this->expiresAt - $skew <= $now;
    }

    /** @return array{access_token: string, expires_at: int, refresh_token: ?string, id_token: ?string, token_type: string, scope: ?string} */
    public function toArray(): array
    {
        return [
            'access_token' => $this->accessToken,
            'expires_at' => $this->expiresAt,
            'refresh_token' => $this->refreshToken,
            'id_token' => $this->idToken,
            'token_type' => $this->tokenType,
            'scope' => $this->scope,
        ];
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        $str = static fn (string $k): ?string => isset($data[$k]) && \is_string($data[$k]) && $data[$k] !== '' ? $data[$k] : null;

        return new self(
            accessToken: $str('access_token') ?? '',
            expiresAt: isset($data['expires_at']) && \is_int($data['expires_at']) ? $data['expires_at'] : 0,
            refreshToken: $str('refresh_token'),
            idToken: $str('id_token'),
            tokenType: $str('token_type') ?? 'Bearer',
            scope: $str('scope'),
        );
    }
}
