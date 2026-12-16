<?php

declare(strict_types=1);

namespace SSOJet\Exception;

/** HTTP 409: the request conflicts with the current state (e.g. removing a tenant's last owner). */
class ConflictException extends ApiException
{
}
