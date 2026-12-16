<?php

declare(strict_types=1);

namespace SSOJet\Http;

/**
 * Exponential backoff with full jitter, capped, honouring Retry-After.
 *
 * Which failures are retried:
 * - rate limits (HTTP 429, and SSOJet's HTTP 401 with error_code 1030) on every
 *   method, because the server rejected the request before acting on it;
 * - 5xx responses and network errors only on idempotent methods (GET, HEAD,
 *   PUT, DELETE, OPTIONS), so a POST is never silently sent twice.
 */
final class RetryPolicy
{
    public function __construct(
        public readonly int $maxRetries = 2,
        public readonly float $baseDelay = 0.5,
        public readonly float $maxDelay = 8.0,
        public readonly float $maxRetryAfter = 30.0,
    ) {
        if ($maxRetries < 0 || $baseDelay < 0 || $maxDelay < 0 || $maxRetryAfter < 0) {
            throw new \InvalidArgumentException('Retry settings must not be negative');
        }
    }

    public static function none(): self
    {
        return new self(0);
    }

    public static function isIdempotent(string $method): bool
    {
        return \in_array(strtoupper($method), ['GET', 'HEAD', 'PUT', 'DELETE', 'OPTIONS'], true);
    }

    /**
     * Delay before retry number $attempt (1-based).
     *
     * @param float|null $retryAfter seconds the server asked us to wait
     * @param float      $random     a value in [0, 1); injectable for tests
     */
    public function delay(int $attempt, ?float $retryAfter = null, ?float $random = null): float
    {
        if ($retryAfter !== null) {
            return min(max(0.0, $retryAfter), $this->maxRetryAfter);
        }
        $random ??= mt_rand() / (mt_getrandmax() + 1);
        $ceiling = min($this->maxDelay, $this->baseDelay * (2 ** ($attempt - 1)));

        return $ceiling * $random;
    }

    /** Parses Retry-After as delta-seconds or an HTTP-date. */
    public static function parseRetryAfter(string $header, int $now): ?float
    {
        $header = trim($header);
        if ($header === '') {
            return null;
        }
        if (ctype_digit($header)) {
            return (float) $header;
        }
        $date = \DateTimeImmutable::createFromFormat(\DATE_RFC7231, $header);
        if ($date === false) {
            return null;
        }

        return (float) max(0, $date->getTimestamp() - $now);
    }
}
