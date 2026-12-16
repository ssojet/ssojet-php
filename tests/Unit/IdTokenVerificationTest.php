<?php

declare(strict_types=1);

namespace SSOJet\Tests\Unit;

use Firebase\JWT\JWT;
use SSOJet\Exception\IdTokenException;
use SSOJet\Tests\Support\MockOidcProvider;

final class IdTokenVerificationTest extends OidcTestCase
{
    public function testValidTokenReturnsClaims(): void
    {
        $claims = $this->client()->verifyIdToken($this->idp->idToken(['nonce' => 'n1']), 'n1');

        self::assertSame('user_1', $claims['sub']);
        self::assertSame('ada@example.com', $claims['email']);
    }

    public function testBadSignatureIsRejected(): void
    {
        $this->idp->addKey('attacker', publish: false);
        // Signed by an unpublished key but claiming the published kid.
        $token = JWT::encode(['iss' => MockOidcProvider::ISSUER, 'aud' => MockOidcProvider::CLIENT_ID, 'sub' => 'x', 'iat' => $this->idp->clock->now, 'exp' => $this->idp->clock->now + 60], $this->idp->keys['attacker'], 'RS256', 'key-1');

        $this->expectException(IdTokenException::class);
        $this->expectExceptionMessage('verification failed');
        $this->client()->verifyIdToken($token);
    }

    public function testTamperedPayloadIsRejected(): void
    {
        [$h, , $s] = explode('.', $this->idp->idToken());
        $payload = rtrim(strtr(base64_encode((string) json_encode(['iss' => MockOidcProvider::ISSUER, 'aud' => MockOidcProvider::CLIENT_ID, 'sub' => 'admin', 'iat' => 1, 'exp' => 2_000_000_000])), '+/', '-_'), '=');

        $this->expectException(IdTokenException::class);
        $this->client()->verifyIdToken("$h.$payload.$s");
    }

    public function testWrongIssuerIsRejected(): void
    {
        $this->expectExceptionObject(new IdTokenException('ID token issuer does not match the provider'));
        $this->client()->verifyIdToken($this->idp->idToken(['iss' => 'https://evil.example/']));
    }

    public function testWrongAudienceIsRejected(): void
    {
        $this->expectExceptionObject(new IdTokenException('ID token audience does not include this client'));
        $this->client()->verifyIdToken($this->idp->idToken(['aud' => 'someone_else']));
    }

    public function testMultipleAudiencesRequireMatchingAzp(): void
    {
        $client = $this->client();
        $ok = $client->verifyIdToken($this->idp->idToken(['aud' => [MockOidcProvider::CLIENT_ID, 'other'], 'azp' => MockOidcProvider::CLIENT_ID]));
        self::assertSame('user_1', $ok['sub']);

        $this->expectExceptionObject(new IdTokenException('ID token authorized party (azp) is not this client'));
        $client->verifyIdToken($this->idp->idToken(['aud' => [MockOidcProvider::CLIENT_ID, 'other']]));
    }

    public function testExpiredTokenIsRejected(): void
    {
        $now = $this->idp->clock->now;
        $this->expectExceptionObject(new IdTokenException('ID token has expired'));
        $this->client()->verifyIdToken($this->idp->idToken(['iat' => $now - 7200, 'exp' => $now - 61]));
    }

    public function testExpiryWithinLeewayIsAccepted(): void
    {
        $now = $this->idp->clock->now;
        $claims = $this->client()->verifyIdToken($this->idp->idToken(['iat' => $now - 7200, 'exp' => $now - 30]));
        self::assertSame('user_1', $claims['sub']);
    }

    public function testNotBeforeInTheFutureIsRejected(): void
    {
        $this->expectException(IdTokenException::class);
        $this->client()->verifyIdToken($this->idp->idToken(['nbf' => $this->idp->clock->now + 600]));
    }

    public function testIssuedInTheFutureIsRejected(): void
    {
        $this->expectException(IdTokenException::class);
        $this->client()->verifyIdToken($this->idp->idToken(['iat' => $this->idp->clock->now + 600]));
    }

    public function testVerificationDoesNotLeakStaticJwtSettings(): void
    {
        $this->client()->verifyIdToken($this->idp->idToken());
        self::assertNull(JWT::$timestamp);
        self::assertSame(0, JWT::$leeway);
    }

    public function testMissingExpIsRejected(): void
    {
        $this->expectExceptionObject(new IdTokenException('ID token has no "exp" claim'));
        $this->client()->verifyIdToken($this->idp->idToken(['exp' => null]));
    }

    public function testMissingIatIsRejected(): void
    {
        $this->expectExceptionObject(new IdTokenException('ID token has no "iat" claim'));
        $this->client()->verifyIdToken($this->idp->idToken(['iat' => null]));
    }

    public function testMissingSubIsRejected(): void
    {
        $this->expectExceptionObject(new IdTokenException('ID token has no "sub" claim'));
        $this->client()->verifyIdToken($this->idp->idToken(['sub' => null]));
    }

    public function testNonceMismatchIsRejected(): void
    {
        $this->expectExceptionObject(new IdTokenException('ID token nonce does not match the login request'));
        $this->client()->verifyIdToken($this->idp->idToken(['nonce' => 'other']), 'expected');
    }

    public function testMissingNonceIsRejectedWhenExpected(): void
    {
        $this->expectException(IdTokenException::class);
        $this->client()->verifyIdToken($this->idp->idToken(), 'expected');
    }

    public function testAlgNoneIsRejected(): void
    {
        $enc = static fn (array $a): string => rtrim(strtr(base64_encode((string) json_encode($a)), '+/', '-_'), '=');
        $now = $this->idp->clock->now;
        $token = $enc(['alg' => 'none', 'typ' => 'JWT']) . '.' . $enc(['iss' => MockOidcProvider::ISSUER, 'aud' => MockOidcProvider::CLIENT_ID, 'sub' => 'x', 'iat' => $now, 'exp' => $now + 60]) . '.';

        $this->expectException(IdTokenException::class);
        $this->client()->verifyIdToken($token);
    }

    public function testAlgNoneWithFakeSignatureIsRejected(): void
    {
        $enc = static fn (array $a): string => rtrim(strtr(base64_encode((string) json_encode($a)), '+/', '-_'), '=');
        $token = $enc(['alg' => 'none']) . '.' . $enc(['sub' => 'x']) . '.c2ln';

        $this->expectExceptionObject(new IdTokenException('ID token algorithm "none" is not allowed'));
        $this->client()->verifyIdToken($token);
    }

    public function testHs256SignedWithThePublicKeyIsRejected(): void
    {
        // The classic RS/HS confusion attack: HMAC keyed with the public PEM.
        $now = $this->idp->clock->now;
        $token = JWT::encode(['iss' => MockOidcProvider::ISSUER, 'aud' => MockOidcProvider::CLIENT_ID, 'sub' => 'x', 'iat' => $now, 'exp' => $now + 60], $this->idp->publicKeyPem(), 'HS256', 'key-1');

        $this->expectExceptionObject(new IdTokenException('ID token algorithm "HS256" is not allowed'));
        $this->client()->verifyIdToken($token);
    }

    public function testHsCannotBeEnabledInConfig(): void
    {
        $this->expectException(\SSOJet\Exception\ConfigurationException::class);
        $this->client(['id_token_signing_algs' => ['HS256']]);
    }

    public function testDisallowedAsymmetricAlgIsRejected(): void
    {
        $this->expectExceptionObject(new IdTokenException('ID token algorithm "RS512" is not allowed'));
        $this->client()->verifyIdToken($this->idp->idToken(alg: 'RS512'));
    }

    public function testUnknownKidTriggersExactlyOneRefetchAndAcceptsRotatedKey(): void
    {
        $client = $this->client(['jwks_refetch_cooldown' => 0]);
        $client->verifyIdToken($this->idp->idToken());
        self::assertSame(1, $this->idp->count('/jwks.json'));

        $this->idp->addKey('key-2');
        $claims = $client->verifyIdToken($this->idp->idToken([], 'key-2'));

        self::assertSame('user_1', $claims['sub']);
        self::assertSame(2, $this->idp->count('/jwks.json'));
    }

    public function testUnknownKidStillUnknownAfterRefetchFails(): void
    {
        $client = $this->client(['jwks_refetch_cooldown' => 0]);
        $client->verifyIdToken($this->idp->idToken());
        $this->idp->addKey('rogue', publish: false);

        try {
            $client->verifyIdToken($this->idp->idToken([], 'rogue'));
            self::fail('expected exception');
        } catch (IdTokenException $e) {
            self::assertStringContainsString('unknown kid', $e->getMessage());
        }
        self::assertSame(2, $this->idp->count('/jwks.json'), 'refetched once, not more');
    }

    public function testRefetchIsRateLimitedByCooldown(): void
    {
        $client = $this->client(['jwks_refetch_cooldown' => 30]);
        $client->verifyIdToken($this->idp->idToken());
        $this->idp->addKey('key-2');

        try {
            $client->verifyIdToken($this->idp->idToken([], 'key-2'));
            self::fail('expected exception');
        } catch (IdTokenException) {
        }
        self::assertSame(1, $this->idp->count('/jwks.json'));

        $this->idp->clock->advance(31);
        $client->verifyIdToken($this->idp->idToken([], 'key-2'));
        self::assertSame(2, $this->idp->count('/jwks.json'));
    }

    public function testTokenWithoutKidUsesTheOnlyKey(): void
    {
        $claims = $this->client()->verifyIdToken($this->idp->idToken(withKid: false));
        self::assertSame('user_1', $claims['sub']);
    }

    public function testTokenWithoutKidIsRejectedWhenKeysAreAmbiguous(): void
    {
        $this->idp->addKey('key-2');
        $this->expectException(IdTokenException::class);
        $this->client()->verifyIdToken($this->idp->idToken(withKid: false));
    }

    public function testSymmetricJwksEntriesAreNeverUsed(): void
    {
        // A JWKS entry of kty "oct" claiming RS256 must not become a key.
        $this->idp->extraJwks[] = ['kty' => 'oct', 'kid' => 'oct-1', 'alg' => 'RS256', 'k' => 'c2VjcmV0'];
        $this->idp->addKey('oct-1', publish: false);

        $this->expectExceptionObject(new IdTokenException('No signing key matches the ID token (unknown kid)'));
        $this->client()->verifyIdToken($this->idp->idToken([], 'oct-1'));
    }

    public function testEncryptionKeysAreNotUsedForSignatures(): void
    {
        $jwk = $this->idp->jwk('key-1');
        $this->idp->published = [];
        $this->idp->extraJwks[] = ['use' => 'enc'] + $jwk;

        $this->expectException(IdTokenException::class);
        $this->client()->verifyIdToken($this->idp->idToken());
    }

    /** @return iterable<string, array{string}> */
    public static function malformedTokens(): iterable
    {
        yield 'empty' => [''];
        yield 'two segments' => ['a.b'];
        yield 'empty signature' => ['eyJhbGciOiJSUzI1NiJ9.e30.'];
        yield 'header not json' => ['bm90anNvbg.e30.c2ln'];
        yield 'header is a list' => ['WzFd.e30.c2ln'];
    }

    /** @dataProvider malformedTokens */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformedTokens')]
    public function testMalformedTokensAreRejected(string $token): void
    {
        $this->expectException(IdTokenException::class);
        $this->client()->verifyIdToken($token);
    }

    public function testNonStringKidIsRejected(): void
    {
        $enc = static fn (array $a): string => rtrim(strtr(base64_encode((string) json_encode($a)), '+/', '-_'), '=');
        $this->expectExceptionObject(new IdTokenException('ID token "kid" header must be a string'));
        $this->client()->verifyIdToken($enc(['alg' => 'RS256', 'kid' => 5]) . '.' . $enc(['sub' => 'x']) . '.c2ln');
    }
}
