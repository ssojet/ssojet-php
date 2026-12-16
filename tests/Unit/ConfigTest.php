<?php

declare(strict_types=1);

namespace SSOJet\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SSOJet\Exception\ConfigurationException;
use SSOJet\Management\ManagementConfig;
use SSOJet\Oidc\ClientConfig;

final class ConfigTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function base(): array
    {
        return ['domain' => 'acme.auth.ssojet.com', 'client_id' => 'c', 'client_secret' => 's', 'redirect_uri' => 'https://app.test/cb'];
    }

    public function testDefaults(): void
    {
        $c = ClientConfig::fromArray(self::base());
        self::assertSame('https://acme.auth.ssojet.com/', $c->issuer);
        self::assertSame(ClientConfig::DEFAULT_SCOPE, $c->scope);
        self::assertSame(60, $c->leeway);
        self::assertSame(['RS256'], $c->idTokenSigningAlgs);
    }

    public function testDomainWithSchemeAndSlashIsNormalised(): void
    {
        self::assertSame('https://acme.auth.ssojet.com/', ClientConfig::fromArray(['domain' => 'https://acme.auth.ssojet.com/'] + self::base())->issuer);
    }

    public function testIssuerOverride(): void
    {
        self::assertSame('https://login.example.com/', ClientConfig::fromArray(['issuer' => 'https://login.example.com/'] + self::base())->issuer);
    }

    public function testLocalhostHttpAllowed(): void
    {
        self::assertSame('http://localhost:8000/cb', ClientConfig::fromArray(['redirect_uri' => 'http://localhost:8000/cb'] + self::base())->redirectUri);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalid(): iterable
    {
        yield 'no domain' => [['domain' => null]];
        yield 'domain with path' => [['domain' => 'acme.com/x']];
        yield 'http issuer' => [['issuer' => 'http://acme.com/']];
        yield 'http redirect' => [['redirect_uri' => 'http://app.test/cb']];
        yield 'relative redirect' => [['redirect_uri' => '/cb']];
        yield 'missing secret' => [['client_secret' => '']];
        yield 'non-string id' => [['client_id' => 5]];
        yield 'negative leeway' => [['leeway' => -1]];
        yield 'string leeway' => [['leeway' => '60']];
        yield 'alg none' => [['id_token_signing_algs' => ['none']]];
        yield 'empty algs' => [['id_token_signing_algs' => []]];
        yield 'bad params' => [['authorization_params' => 'x']];
        yield 'nested params' => [['authorization_params' => ['a' => ['b']]]];
        yield 'http post logout' => [['post_logout_redirect_uri' => 'http://app.test/']];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('invalid')]
    public function testInvalid(array $override): void
    {
        $this->expectException(ConfigurationException::class);
        ClientConfig::fromArray($override + self::base());
    }

    public function testManagementDefaults(): void
    {
        $c = ManagementConfig::fromArray(['client_id' => ' id ', 'client_secret' => 's3cret']);
        self::assertSame('id', $c->clientId);
        self::assertSame('https://api.ssojet.com/api/v1', $c->apiUrl);
        self::assertSame('sys_owner', $c->scope);
        self::assertStringNotContainsString('s3cret', print_r($c, true));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidManagement(): iterable
    {
        yield 'no id' => [['client_secret' => 's']];
        yield 'no secret' => [['client_id' => 'c']];
        yield 'http api' => [['client_id' => 'c', 'client_secret' => 's', 'api_url' => 'http://api.ssojet.com']];
        yield 'api not string' => [['client_id' => 'c', 'client_secret' => 's', 'api_url' => 1]];
        yield 'bad scope' => [['client_id' => 'c', 'client_secret' => 's', 'scope' => 'root']];
        yield 'bad margin' => [['client_id' => 'c', 'client_secret' => 's', 'token_refresh_margin' => -5]];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('invalidManagement')]
    public function testInvalidManagement(array $options): void
    {
        $this->expectException(ConfigurationException::class);
        ManagementConfig::fromArray($options);
    }
}
