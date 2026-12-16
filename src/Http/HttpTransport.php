<?php

declare(strict_types=1);

namespace SSOJet\Http;

use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use SSOJet\Exception\NetworkException;
use SSOJet\Support\SystemClock;

/**
 * PSR-18 sender with retries. Shared by the OIDC and Management clients.
 *
 * @internal
 */
final class HttpTransport
{
    /** SSOJet answers a rate limit with HTTP 401 and this error_code. */
    public const RATE_LIMIT_ERROR_CODE = 1030;

    public const USER_AGENT = 'ssojet-php/' . \SSOJet\Version::VERSION;

    public readonly ClientInterface $client;
    public readonly RequestFactoryInterface $requestFactory;
    public readonly StreamFactoryInterface $streamFactory;
    public readonly ClockInterface $clock;

    public function __construct(
        ?ClientInterface $client = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
        public readonly RetryPolicy $retryPolicy = new RetryPolicy(),
        private readonly Sleeper $sleeper = new RealSleeper(),
        ?ClockInterface $clock = null,
    ) {
        $this->client = $client ?? Psr18ClientDiscovery::find();
        $this->requestFactory = $requestFactory ?? Psr17FactoryDiscovery::findRequestFactory();
        $this->streamFactory = $streamFactory ?? Psr17FactoryDiscovery::findStreamFactory();
        $this->clock = $clock ?? new SystemClock();
    }

    /**
     * @param array<string, string> $headers
     */
    public function createRequest(string $method, string $uri, array $headers = [], ?string $body = null): RequestInterface
    {
        $request = $this->requestFactory->createRequest($method, $uri)
            ->withHeader('User-Agent', self::USER_AGENT)
            ->withHeader('Accept', 'application/json');
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ($body !== null) {
            $request = $request->withBody($this->streamFactory->createStream($body));
        }

        return $request;
    }

    /**
     * Sends with retries. `$build` is called before every attempt so that the
     * request (for example its bearer token) can change between attempts.
     *
     * @param callable(int $attempt): RequestInterface $build
     */
    public function send(callable $build, ?bool $idempotent = null): ResponseInterface
    {
        $attempt = 0;
        while (true) {
            $request = $build($attempt);
            $canRetryUnsafe = $idempotent ?? RetryPolicy::isIdempotent($request->getMethod());
            $more = $attempt < $this->retryPolicy->maxRetries;

            try {
                $response = $this->client->sendRequest($request);
            } catch (ClientExceptionInterface $e) {
                if ($more && $canRetryUnsafe) {
                    $this->sleeper->sleep($this->retryPolicy->delay(++$attempt));
                    continue;
                }
                throw new NetworkException(
                    sprintf('Could not reach SSOJet (%s): %s', $request->getUri()->getHost(), $e::class),
                    0,
                    'network_error',
                    null,
                    null,
                    $e,
                );
            }

            $status = $response->getStatusCode();
            $rateLimited = $status === 429 || ($status === 401 && self::isRateLimitBody($response));
            $retryable = $rateLimited || ($status >= 500 && $canRetryUnsafe);
            if (!$more || !$retryable) {
                return $response;
            }

            $retryAfter = RetryPolicy::parseRetryAfter(
                $response->getHeaderLine('Retry-After'),
                $this->clock->now()->getTimestamp(),
            );
            $this->sleeper->sleep($this->retryPolicy->delay(++$attempt, $retryAfter));
        }
    }

    public static function isRateLimitBody(ResponseInterface $response): bool
    {
        $data = self::decodeJson($response);

        return isset($data['error_code']) && is_numeric($data['error_code']) && (int) $data['error_code'] === self::RATE_LIMIT_ERROR_CODE;
    }

    /**
     * Reads the body as a JSON object. Returns null when it is empty or not an object.
     *
     * @return array<string, mixed>|null
     */
    public static function decodeJson(ResponseInterface $response): ?array
    {
        $body = $response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $text = (string) $body;
        if ($body->isSeekable()) {
            $body->rewind();
        }
        if ($text === '') {
            return null;
        }
        try {
            $data = json_decode($text, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!\is_array($data) || ($data !== [] && array_is_list($data))) {
            return null;
        }

        /** @var array<string, mixed> $data */
        return $data;
    }
}
