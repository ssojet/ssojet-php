<?php

declare(strict_types=1);

namespace SSOJet\Support;

/**
 * Confines a post-login or post-logout redirect to a same-origin path.
 *
 * Anything that could leave the application's origin collapses to `/`:
 * absolute URLs, protocol-relative `//host`, backslash tricks such as `/\host`,
 * and control characters that browsers strip before parsing.
 */
final class ReturnTo
{
    public static function sanitize(mixed $returnTo, string $fallback = '/'): string
    {
        if (!\is_string($returnTo) || $returnTo === '') {
            return $fallback;
        }
        if ($returnTo === '/') {
            return '/';
        }
        // A single '/' followed by something that is neither '/' nor '\'.
        if (preg_match('#^/[^/\\\\]#', $returnTo) !== 1) {
            return $fallback;
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $returnTo) === 1) {
            return $fallback;
        }
        // Backslashes anywhere are normalised to '/' by some browsers.
        if (str_contains($returnTo, '\\')) {
            return $fallback;
        }
        if (\strlen($returnTo) > 2048) {
            return $fallback;
        }

        return $returnTo;
    }
}
