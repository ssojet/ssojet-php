<?php

declare(strict_types=1);

namespace SSOJet\Oidc;

/** Redirect the browser to `$url`, and keep `$transaction` in the server-side session. */
final class AuthorizationRequest
{
    public function __construct(
        public readonly string $url,
        public readonly Transaction $transaction,
    ) {
    }
}
