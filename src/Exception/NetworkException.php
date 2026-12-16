<?php

declare(strict_types=1);

namespace SSOJet\Exception;

/** The HTTP request could not be sent or no response arrived (DNS, TLS, timeout...). */
class NetworkException extends ApiException
{
}
