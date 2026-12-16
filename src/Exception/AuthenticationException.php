<?php

declare(strict_types=1);

namespace SSOJet\Exception;

/** HTTP 401: the management token was missing, invalid or expired. */
class AuthenticationException extends ApiException
{
}
