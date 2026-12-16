<?php

declare(strict_types=1);

namespace SSOJet\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SSOJet\Support\Base64Url;
use SSOJet\Support\ReturnTo;

final class ReturnToTest extends TestCase
{
    /** @return iterable<array{mixed, string}> */
    public static function cases(): iterable
    {
        yield ['/', '/'];
        yield ['/dashboard', '/dashboard'];
        yield ['/a/b?x=1#frag', '/a/b?x=1#frag'];
        yield [null, '/'];
        yield ['', '/'];
        yield [['/x'], '/'];
        yield ['https://evil.example', '/'];
        yield ['//evil.example', '/'];
        yield ['/\\evil.example', '/'];
        yield ['\\\\evil.example', '/'];
        yield ['/x\\y', '/'];
        yield ["/\tevil", '/'];
        yield ["/ok\r\nSet-Cookie: x", '/'];
        yield ['javascript:alert(1)', '/'];
        yield ['relative/path', '/'];
        yield ['/' . str_repeat('a', 2048), '/'];
    }

    #[DataProvider('cases')]
    public function testSanitize(mixed $input, string $expected): void
    {
        self::assertSame($expected, ReturnTo::sanitize($input));
    }

    public function testFallback(): void
    {
        self::assertSame('/home', ReturnTo::sanitize('//evil', '/home'));
    }

    public function testBase64UrlRandomRejectsNonPositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Base64Url::random(0);
    }
}
