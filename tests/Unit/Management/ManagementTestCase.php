<?php

declare(strict_types=1);

namespace SSOJet\Tests\Unit\Management;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use SSOJet\Http\RetryPolicy;
use SSOJet\Management\ManagementClient;
use SSOJet\Tests\Support\ArrayCache;
use SSOJet\Tests\Support\FixedClock;
use SSOJet\Tests\Support\RecordingSleeper;

abstract class ManagementTestCase extends TestCase
{
    protected const API = 'https://api.ssojet.test/api/v1';

    protected MockHandler $mock;
    protected FixedClock $clock;
    protected RecordingSleeper $sleeper;

    /** @var list<array{request: RequestInterface}> */
    protected array $history = [];

    protected function setUp(): void
    {
        $this->mock = new MockHandler();
        $this->clock = new FixedClock();
        $this->sleeper = new RecordingSleeper();
        $this->history = [];
    }

    protected function mgmt(?ArrayCache $cache = null, int $retries = 2): ManagementClient
    {
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));

        return new ManagementClient(
            ['client_id' => 'm2m_id', 'client_secret' => 'm2m_secret', 'api_url' => self::API . '/'],
            new Client(['handler' => $stack, 'http_errors' => false]),
            cache: $cache,
            clock: $this->clock,
            retryPolicy: new RetryPolicy($retries),
            sleeper: $this->sleeper,
        );
    }

    /** @param array<mixed>|string $body */
    protected static function json(array|string $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], \is_string($body) ? $body : json_encode($body, \JSON_THROW_ON_ERROR));
    }

    protected static function token(string $value = 'tok_1', int $expiresIn = 3600): Response
    {
        return self::json(['access_token' => $value, 'token_type' => 'Bearer', 'expires_in' => $expiresIn]);
    }

    protected function request(int $index): RequestInterface
    {
        return $this->history[$index]['request'];
    }

    /** @return array<string, string|list<string>> */
    protected static function query(RequestInterface $r): array
    {
        $out = [];
        foreach (explode('&', $r->getUri()->getQuery()) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$k, $v] = array_map('rawurldecode', explode('=', $pair, 2) + [1 => '']);
            if (isset($out[$k])) {
                $out[$k] = array_merge((array) $out[$k], [$v]);
            } else {
                $out[$k] = $v;
            }
        }

        return $out;
    }
}
