<?php

declare(strict_types=1);

namespace SSOJet\Exception;

/** HTTP 403: the token is valid but not allowed to do this. */
class AuthorizationException extends ApiException
{
}
