<?php

declare(strict_types=1);

namespace SSOJet\Exception;

/**
 * Base class for every exception this SDK throws. Catch this to handle all
 * SDK failures in one place.
 *
 * Messages never contain client secrets, access tokens, refresh tokens or
 * authorization codes.
 */
class SSOJetException extends \RuntimeException
{
}
