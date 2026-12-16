<?php

declare(strict_types=1);

namespace SSOJet\Support;

/** @internal */
final class Base64Url
{
    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** Cryptographically random URL-safe string; 32 bytes encode to 43 characters. */
    public static function random(int $bytes = 32): string
    {
        if ($bytes < 1) {
            throw new \InvalidArgumentException('Byte length must be positive');
        }

        return self::encode(random_bytes($bytes));
    }
}
