<?php

declare(strict_types=1);

namespace SSOJet\Oidc;

use SSOJet\Support\Base64Url;

/** RFC 7636 PKCE with the S256 method. */
final class Pkce
{
    /** 32 random bytes, base64url: 43 characters, inside the RFC's 43-128 range. */
    public static function verifier(): string
    {
        return Base64Url::random(32);
    }

    public static function challenge(string $verifier): string
    {
        return Base64Url::encode(hash('sha256', $verifier, true));
    }
}
