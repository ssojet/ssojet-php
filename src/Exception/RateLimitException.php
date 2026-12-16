<?php

declare(strict_types=1);

namespace SSOJet\Exception;

/**
 * SSOJet rate-limited the request and the SDK's retries were exhausted.
 * `retryAfter` is the server's suggested wait in seconds, when it sent one.
 */
class RateLimitException extends ApiException
{
    public function __construct(
        string $message,
        int $statusCode = 429,
        ?string $errorKey = null,
        ?int $errorCode = null,
        ?string $requestId = null,
        public readonly ?int $retryAfter = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $errorKey, $errorCode, $requestId, $previous);
    }
}
