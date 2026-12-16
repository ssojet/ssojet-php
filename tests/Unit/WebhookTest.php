<?php

declare(strict_types=1);

namespace SSOJet\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SSOJet\Exception\WebhookVerificationException;
use SSOJet\Webhook;

final class WebhookTest extends TestCase
{
    private const SECRET = 'test_secret_123';
    private const BODY = '{"event":"user.created","event_id":"evt_01","data":{"test":true},"created_at":"2023-11-14T22:13:20Z"}';
    private const SIGNATURE = 'v1,IA9oKfY9RE9LYwwleXj32iVDqy3dkIcJLaPrk2nyH4I=';
    private const TS = 1700000000;

    /** @return array<string, string> */
    private static function headers(string $signature = self::SIGNATURE): array
    {
        return ['webhook-id' => 'evt_01', 'webhook-timestamp' => (string) self::TS, 'webhook-signature' => $signature];
    }

    public function testKnownAnswerVector(): void
    {
        $payload = Webhook::verify(self::BODY, self::headers(), self::SECRET, 300, self::TS);

        self::assertSame('user.created', $payload['event']);
        self::assertSame(['test' => true], $payload['data']);
        self::assertSame(self::SIGNATURE, Webhook::sign(self::BODY, 'evt_01', self::TS, self::SECRET));
    }

    public function testHeaderNamesAreCaseInsensitiveAndMayBeArrays(): void
    {
        $headers = ['Webhook-Id' => ['evt_01'], 'WEBHOOK-TIMESTAMP' => [(string) self::TS], 'Webhook-Signature' => [self::SIGNATURE]];
        self::assertSame('evt_01', Webhook::verify(self::BODY, $headers, self::SECRET, 300, self::TS)['event_id']);
    }

    public function testOneValidAmongSeveralSignaturesIsAccepted(): void
    {
        $sig = 'v1,AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= v2,whatever ' . self::SIGNATURE;
        self::assertIsArray(Webhook::verify(self::BODY, self::headers($sig), self::SECRET, 300, self::TS));
    }

    public function testOtherVersionsAreIgnored(): void
    {
        $this->expectException(WebhookVerificationException::class);
        Webhook::verify(self::BODY, self::headers('v1a,' . substr(self::SIGNATURE, 3)), self::SECRET, 300, self::TS);
    }

    /** @return iterable<string, array{string, array<string, string>, string}> */
    public static function tampered(): iterable
    {
        yield 'body changed' => [str_replace('true', 'false', self::BODY), self::headers(), self::SECRET];
        yield 'body whitespace' => [self::BODY . ' ', self::headers(), self::SECRET];
        yield 'wrong secret' => [self::BODY, self::headers(), 'test_secret_124'];
        yield 'secret base64-decoded is not the key' => [self::BODY, self::headers(), base64_encode(self::SECRET)];
        yield 'id changed' => [self::BODY, ['webhook-id' => 'evt_02'] + self::headers(), self::SECRET];
        yield 'timestamp changed' => [self::BODY, ['webhook-timestamp' => (string) (self::TS + 1)] + self::headers(), self::SECRET];
        yield 'signature truncated' => [self::BODY, self::headers(substr(self::SIGNATURE, 0, -2)), self::SECRET];
        yield 'no version prefix' => [self::BODY, self::headers(substr(self::SIGNATURE, 3)), self::SECRET];
        yield 'missing id' => [self::BODY, ['webhook-id' => ''] + self::headers(), self::SECRET];
        yield 'missing signature' => [self::BODY, ['webhook-id' => 'evt_01', 'webhook-timestamp' => (string) self::TS], self::SECRET];
        yield 'non-numeric timestamp' => [self::BODY, ['webhook-timestamp' => '1700000000.5'] + self::headers(), self::SECRET];
        yield 'empty secret' => [self::BODY, self::headers(), ''];
        yield 'legacy header only' => [self::BODY, ['webhook-id' => 'evt_01', 'webhook-timestamp' => (string) self::TS, 'ssojet-signature' => 'ABC'], self::SECRET];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('tampered')]
    public function testTamperingIsRejected(string $body, array $headers, string $secret): void
    {
        $this->expectException(WebhookVerificationException::class);
        Webhook::verify($body, $headers, $secret, 300, self::TS);
    }

    public function testToleranceBoundaries(): void
    {
        self::assertIsArray(Webhook::verify(self::BODY, self::headers(), self::SECRET, 300, self::TS + 300));
        self::assertIsArray(Webhook::verify(self::BODY, self::headers(), self::SECRET, 300, self::TS - 300));
    }

    public function testTooOldIsRejected(): void
    {
        $this->expectExceptionObject(new WebhookVerificationException('Webhook timestamp is too old'));
        Webhook::verify(self::BODY, self::headers(), self::SECRET, 300, self::TS + 301);
    }

    public function testTooFarInFutureIsRejected(): void
    {
        $this->expectExceptionObject(new WebhookVerificationException('Webhook timestamp is too far in the future'));
        Webhook::verify(self::BODY, self::headers(), self::SECRET, 300, self::TS - 301);
    }

    public function testDefaultNowUsesSystemTime(): void
    {
        $this->expectExceptionObject(new WebhookVerificationException('Webhook timestamp is too old'));
        Webhook::verify(self::BODY, self::headers(), self::SECRET);
    }

    public function testNegativeToleranceIsRejected(): void
    {
        $this->expectException(WebhookVerificationException::class);
        Webhook::verify(self::BODY, self::headers(), self::SECRET, -1, self::TS);
    }

    public function testValidSignatureOverNonJsonBodyIsRejected(): void
    {
        $body = 'not json';
        $headers = self::headers(Webhook::sign($body, 'evt_01', self::TS, self::SECRET));
        $this->expectExceptionObject(new WebhookVerificationException('Webhook payload is not valid JSON'));
        Webhook::verify($body, $headers, self::SECRET, 300, self::TS);
    }

    public function testValidSignatureOverScalarJsonIsRejected(): void
    {
        $body = '"x"';
        $headers = self::headers(Webhook::sign($body, 'evt_01', self::TS, self::SECRET));
        $this->expectExceptionObject(new WebhookVerificationException('Webhook payload is not a JSON object'));
        Webhook::verify($body, $headers, self::SECRET, 300, self::TS);
    }
}
