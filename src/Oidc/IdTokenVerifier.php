<?php

declare(strict_types=1);

namespace SSOJet\Oidc;

use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Psr\Clock\ClockInterface;
use SSOJet\Exception\IdTokenException;

/**
 * Verifies ID tokens: signature against the provider's JWKS, then iss, aud,
 * azp, exp, nbf/iat (with leeway), sub and, when given, nonce.
 *
 * `none` and every HS* algorithm are refused before any key lookup, and only
 * RSA/EC keys are ever loaded, so algorithm-confusion attacks have nothing to use.
 *
 * @internal
 */
final class IdTokenVerifier
{
    /**
     * @param list<string> $allowedAlgs
     */
    public function __construct(
        private readonly JwksProvider $jwks,
        private readonly ClockInterface $clock,
        private readonly string $clientId,
        private readonly array $allowedAlgs,
        private readonly int $leeway,
    ) {
    }

    /**
     * @return array<string, mixed> the verified claims
     */
    public function verify(string $token, ProviderMetadata $meta, ?string $expectedNonce = null): array
    {
        $parts = explode('.', $token);
        if (\count($parts) !== 3 || \in_array('', $parts, true)) {
            throw new IdTokenException('ID token is not a signed JWT');
        }
        $header = self::decodeSegment($parts[0]);
        $alg = $header['alg'] ?? null;
        if (!\is_string($alg) || !\in_array($alg, $this->allowedAlgs, true)) {
            throw new IdTokenException(sprintf(
                'ID token algorithm "%s" is not allowed',
                \is_string($alg) ? substr($alg, 0, 20) : '?',
            ));
        }
        $kid = $header['kid'] ?? null;
        if ($kid !== null && !\is_string($kid)) {
            throw new IdTokenException('ID token "kid" header must be a string');
        }

        $key = $this->jwks->find($meta->jwksUri, $kid, $alg)
            ?? throw new IdTokenException('No signing key matches the ID token (unknown kid)');

        $now = $this->clock->now()->getTimestamp();
        $prevTimestamp = JWT::$timestamp;
        $prevLeeway = JWT::$leeway;
        JWT::$timestamp = $now;
        JWT::$leeway = $this->leeway;
        try {
            JWT::decode($token, $key);
        } catch (ExpiredException $e) {
            throw new IdTokenException('ID token has expired', null, $e);
        } catch (\Throwable $e) {
            throw new IdTokenException('ID token verification failed: ' . $e->getMessage(), null, $e);
        } finally {
            JWT::$timestamp = $prevTimestamp;
            JWT::$leeway = $prevLeeway;
        }

        // Claims are read only now that the signature is known to be good.
        $claims = self::decodeSegment($parts[1]);

        if (($claims['iss'] ?? null) !== $meta->issuer) {
            throw new IdTokenException('ID token issuer does not match the provider');
        }

        $aud = $claims['aud'] ?? null;
        $audiences = \is_string($aud) ? [$aud] : (\is_array($aud) ? $aud : []);
        if (!\in_array($this->clientId, $audiences, true)) {
            throw new IdTokenException('ID token audience does not include this client');
        }
        if (\count($audiences) > 1 || isset($claims['azp'])) {
            if (($claims['azp'] ?? null) !== $this->clientId) {
                throw new IdTokenException('ID token authorized party (azp) is not this client');
            }
        }

        if (!isset($claims['exp']) || !is_numeric($claims['exp'])) {
            throw new IdTokenException('ID token has no "exp" claim');
        }
        if (!isset($claims['iat']) || !is_numeric($claims['iat'])) {
            throw new IdTokenException('ID token has no "iat" claim');
        }

        if (!isset($claims['sub']) || !\is_string($claims['sub']) || $claims['sub'] === '') {
            throw new IdTokenException('ID token has no "sub" claim');
        }

        if ($expectedNonce !== null) {
            $nonce = $claims['nonce'] ?? null;
            if (!\is_string($nonce) || !hash_equals($expectedNonce, $nonce)) {
                throw new IdTokenException('ID token nonce does not match the login request');
            }
        }

        return $claims;
    }

    /** @return array<string, mixed> */
    private static function decodeSegment(string $segment): array
    {
        try {
            $data = json_decode(JWT::urlsafeB64Decode($segment), true, 64, \JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            throw new IdTokenException('ID token is malformed', null, $e);
        }
        if (!\is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new IdTokenException('ID token is malformed');
        }

        /** @var array<string, mixed> $data */
        return $data;
    }
}
