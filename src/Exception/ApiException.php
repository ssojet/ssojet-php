<?php

declare(strict_types=1);

namespace SSOJet\Exception;

/**
 * An SSOJet API request failed.
 *
 * - `statusCode`: the HTTP status, or 0 when no response was received.
 * - `errorKey`:   SSOJet's `error` string (e.g. `invalid_request`), when given.
 * - `errorCode`:  SSOJet's numeric `error_code`, when given.
 * - `requestId`:  the `x-request-id` response header, for support requests.
 *
 * The message is built from the API's error description only; request bodies,
 * headers and credentials are never included.
 */
class ApiException extends SSOJetException
{
    public function __construct(
        string $message,
        public readonly int $statusCode = 0,
        public readonly ?string $errorKey = null,
        public readonly ?int $errorCode = null,
        public readonly ?string $requestId = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }
}
