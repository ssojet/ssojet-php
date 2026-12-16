<?php

declare(strict_types=1);

namespace SSOJet\Exception;

/**
 * A token request failed, or a token failed verification. `oauthError` holds
 * the OAuth `error` code returned by the token endpoint, when there was one.
 */
class TokenException extends SSOJetException
{
    public function __construct(
        string $message,
        public readonly ?string $oauthError = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
