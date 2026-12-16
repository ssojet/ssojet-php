<?php

declare(strict_types=1);

namespace SSOJet\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use SSOJet\Exception\NetworkException;
use SSOJet\Http\HttpTransport;
use SSOJet\Http\RetryPolicy;
use SSOJet\Tests\Support\FixedClock;
use SSOJet\Tests\Support\RecordingSleeper;

final class HttpTransportTest extends TestCase
{
    private RecordingSleeper $sleeper;

    /** @param list<mixed> $queue */
    private function transport(MockHandler $mock, int $retries = 2): HttpTransport
    {
        $this->sleeper = new RecordingSleeper();
        $f = new HttpFactory();

        return new HttpTransport(
            new Client(['handler' => HandlerStack::create($mock), 'http_errors' => false]),
            $f,
            $f,
            new RetryPolicy($retries),
            $this->sleeper,
            new FixedClock(),
        );
    }

    private function send(HttpTransport $t, string $method = 'GET'): Response
    {
        $r = $t->send(fn () => $t->createRequest($method, 'https://api.ssojet.test/x'));
        \assert($r instanceof Response);

        return $r;
    }

    public function testRetries429ThenSucceeds(): void
    {
        $mock = new MockHandler([new Response(429), new Response(429), new Response(200)]);
        self::assertSame(200, $this->send($this->transport($mock))->getStatusCode());
        self::assertCount(2, $this->sleeper->sleeps);
    }

    public function testRetriesRateLimitOnPostToo(): void
    {
        $mock = new MockHandler([new Response(429), new Response(201)]);
        self::assertSame(201, $this->send($this->transport($mock), 'POST')->getStatusCode());
    }

    public function testSsojet401RateLimitIsRetried(): void
    {
        $mock = new MockHandler([
            new Response(401, [], '{"error":"rate_limit_exceeded","error_code":1030}'),
            new Response(200),
        ]);
        self::assertSame(200, $this->send($this->transport($mock))->getStatusCode());
    }

    public function testPlain401IsNotRetried(): void
    {
        $mock = new MockHandler([new Response(401, [], '{"error":"invalid_access_token","error_code":2001}'), new Response(200)]);
        self::assertSame(401, $this->send($this->transport($mock))->getStatusCode());
        self::assertSame([], $this->sleeper->sleeps);
    }

    public function testHonoursRetryAfterSeconds(): void
    {
        $mock = new MockHandler([new Response(429, ['Retry-After' => '7']), new Response(200)]);
        $this->send($this->transport($mock));
        self::assertSame([7.0], $this->sleeper->sleeps);
    }

    public function testRetryAfterIsCapped(): void
    {
        $mock = new MockHandler([new Response(503, ['Retry-After' => '3600']), new Response(200)]);
        $this->send($this->transport($mock));
        self::assertSame([30.0], $this->sleeper->sleeps);
    }

    public function testHonoursRetryAfterHttpDate(): void
    {
        $date = gmdate('D, d M Y H:i:s', 1_700_000_000 + 4) . ' GMT';
        $mock = new MockHandler([new Response(429, ['Retry-After' => $date]), new Response(200)]);
        $this->send($this->transport($mock));
        self::assertSame([4.0], $this->sleeper->sleeps);
    }

    public function testGivesUpAfterMaxRetries(): void
    {
        $mock = new MockHandler([new Response(500), new Response(502), new Response(503)]);
        self::assertSame(503, $this->send($this->transport($mock))->getStatusCode());
        self::assertCount(2, $this->sleeper->sleeps);
    }

    public function testPostIsNotRetriedOn5xx(): void
    {
        $mock = new MockHandler([new Response(500), new Response(200)]);
        self::assertSame(500, $this->send($this->transport($mock), 'POST')->getStatusCode());
    }

    public function testPutAndDeleteAreRetriedOn5xx(): void
    {
        foreach (['PUT', 'DELETE'] as $m) {
            $mock = new MockHandler([new Response(500), new Response(200)]);
            self::assertSame(200, $this->send($this->transport($mock), $m)->getStatusCode());
        }
    }

    public function testNetworkErrorRetriedForGetThenWrapped(): void
    {
        $req = new Request('GET', 'https://api.ssojet.test/x');
        $mock = new MockHandler([new ConnectException('down', $req), new ConnectException('down', $req), new ConnectException('secret-ish detail', $req)]);
        try {
            $this->send($this->transport($mock));
            self::fail('expected exception');
        } catch (NetworkException $e) {
            self::assertSame(0, $e->statusCode);
            self::assertSame('network_error', $e->errorKey);
            self::assertStringNotContainsString('secret-ish', $e->getMessage());
            self::assertStringContainsString('api.ssojet.test', $e->getMessage());
        }
        self::assertCount(2, $this->sleeper->sleeps);
    }

    public function testNetworkErrorNotRetriedForPost(): void
    {
        $req = new Request('POST', 'https://api.ssojet.test/x');
        $mock = new MockHandler([new ConnectException('down', $req), new Response(200)]);
        $this->expectException(NetworkException::class);
        $this->send($this->transport($mock), 'POST');
    }

    public function testBackoffIsExponentialWithFullJitterAndCapped(): void
    {
        $p = new RetryPolicy(5, 0.5, 8.0);
        // ceiling = min(8, 0.5 * 2^(n-1)); delay = ceiling * random
        self::assertEqualsWithDelta(0.25, $p->delay(1, null, 0.5), 1e-9);
        self::assertEqualsWithDelta(0.5, $p->delay(2, null, 0.5), 1e-9);
        self::assertEqualsWithDelta(1.0, $p->delay(3, null, 0.5), 1e-9);
        self::assertEqualsWithDelta(4.0, $p->delay(10, null, 0.5), 1e-9, 'capped at maxDelay');
        self::assertSame(0.0, $p->delay(3, null, 0.0));
        $random = $p->delay(2);
        self::assertGreaterThanOrEqual(0.0, $random);
        self::assertLessThan(1.0, $random, 'attempt 2 ceiling is 1s');
    }

    public function testRetryPolicyValidation(): void
    {
        self::assertSame(0, RetryPolicy::none()->maxRetries);
        self::assertNull(RetryPolicy::parseRetryAfter('', 0));
        self::assertNull(RetryPolicy::parseRetryAfter('soon', 0));
        self::assertSame(0.0, RetryPolicy::parseRetryAfter('Tue, 14 Nov 2000 22:13:20 GMT', 1_700_000_000));
        $this->expectException(\InvalidArgumentException::class);
        new RetryPolicy(-1);
    }

    public function testDecodeJson(): void
    {
        self::assertNull(HttpTransport::decodeJson(new Response(200, [], '')));
        self::assertNull(HttpTransport::decodeJson(new Response(200, [], '[1,2]')));
        self::assertNull(HttpTransport::decodeJson(new Response(200, [], '{bad')));
        self::assertSame(['a' => 1], HttpTransport::decodeJson(new Response(200, [], '{"a":1}')));
    }

    public function testUserAgent(): void
    {
        $mock = new MockHandler([new Response(200)]);
        $this->send($this->transport($mock));
        self::assertStringStartsWith('ssojet-php/', (string) $mock->getLastRequest()?->getHeaderLine('User-Agent'));
    }

    public function testDefaultsAreDiscovered(): void
    {
        $t = new HttpTransport();
        self::assertInstanceOf(\Psr\Http\Client\ClientInterface::class, $t->client);
    }

    public function testRealSleeper(): void
    {
        $start = microtime(true);
        (new \SSOJet\Http\RealSleeper())->sleep(0.01);
        (new \SSOJet\Http\RealSleeper())->sleep(0);
        self::assertGreaterThanOrEqual(0.009, microtime(true) - $start);
    }
}
