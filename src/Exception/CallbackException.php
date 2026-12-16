<?php

declare(strict_types=1);

namespace SSOJet\Exception;

/**
 * The redirect back from SSOJet was invalid, forged, expired, or reported an
 * error.
 *
 * `error` and `errorDescription` come straight off the callback query string,
 * which anyone can craft: escape them before displaying or logging them.
 */
class CallbackException extends SSOJetException
{
    public function __construct(
        string $message,
        public readonly ?string $error = null,
        public readonly ?string $errorDescription = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
