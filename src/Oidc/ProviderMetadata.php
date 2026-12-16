<?php

declare(strict_types=1);

namespace SSOJet\Oidc;

/** The parts of the OpenID Provider metadata this SDK uses. */
final class ProviderMetadata
{
    /**
     * @param array<string, mixed> $raw the full discovery document
     */
    public function __construct(
        public readonly string $issuer,
        public readonly string $authorizationEndpoint,
        public readonly string $tokenEndpoint,
        public readonly string $jwksUri,
        public readonly ?string $userinfoEndpoint,
        public readonly ?string $endSessionEndpoint,
        public readonly array $raw,
    ) {
    }
}
