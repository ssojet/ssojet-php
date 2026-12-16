<?php

declare(strict_types=1);

namespace SSOJet\Oidc;

/** A completed login: verified ID token claims, the tokens, and where to send the user. */
final class CallbackResult
{
    /**
     * @param array<string, mixed> $claims verified ID token claims (`sub`, `email`, ...)
     */
    public function __construct(
        public readonly array $claims,
        public readonly TokenSet $tokens,
        public readonly string $returnTo,
    ) {
    }
}
