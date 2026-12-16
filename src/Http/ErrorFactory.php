<?php

declare(strict_types=1);

namespace SSOJet\Http;

use Psr\Http\Message\ResponseInterface;
use SSOJet\Exception\ApiException;
use SSOJet\Exception\AuthenticationException;
use SSOJet\Exception\AuthorizationException;
use SSOJet\Exception\BadRequestException;
use SSOJet\Exception\ConflictException;
use SSOJet\Exception\NotFoundException;
use SSOJet\Exception\RateLimitException;
use SSOJet\Exception\ServerException;

/**
 * Turns an error response into a typed exception. The message comes from the
 * API's error fields only, truncated, and never echoes the request.
 *
 * @internal
 */
final class ErrorFactory
{
    private const MAX_MESSAGE = 300;

    public static function fromResponse(ResponseInterface $response, string $context, int $now): ApiException
    {
        $status = $response->getStatusCode();
        $data = HttpTransport::decodeJson($response) ?? [];
        $errorKey = isset($data['error']) && \is_string($data['error']) && $data['error'] !== '' ? $data['error'] : null;
        $errorCode = isset($data['error_code']) && is_numeric($data['error_code']) ? (int) $data['error_code'] : null;
        $description = isset($data['error_description']) && \is_string($data['error_description']) ? $data['error_description'] : '';
        $requestId = $response->getHeaderLine('X-Request-Id');
        $requestId = $requestId === '' ? null : $requestId;

        if ($description === '' && $data === []) {
            // SSOJet answers some refusals (e.g. removing the last owner) with plain text.
            $description = trim(strip_tags((string) $response->getBody()));
        }
        $detail = $description !== '' ? $description : ($errorKey ?? '');
        $message = sprintf('%s failed with HTTP %d', $context, $status);
        if ($detail !== '') {
            $message .= ': ' . self::truncate($detail);
        }

        if ($status === 429 || $errorCode === HttpTransport::RATE_LIMIT_ERROR_CODE) {
            $retryAfter = RetryPolicy::parseRetryAfter($response->getHeaderLine('Retry-After'), $now);

            return new RateLimitException($message, $status, $errorKey ?? 'rate_limited', $errorCode, $requestId, $retryAfter === null ? null : (int) ceil($retryAfter));
        }

        $class = match (true) {
            $status === 400, $status === 422 => BadRequestException::class,
            $status === 401 => AuthenticationException::class,
            $status === 403 => AuthorizationException::class,
            $status === 404 => NotFoundException::class,
            $status === 409 => ConflictException::class,
            $status >= 500 => ServerException::class,
            default => ApiException::class,
        };

        return new $class($message, $status, $errorKey, $errorCode, $requestId);
    }

    private static function truncate(string $text): string
    {
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;

        return \strlen($text) > self::MAX_MESSAGE ? substr($text, 0, self::MAX_MESSAGE) . '...' : $text;
    }
}
