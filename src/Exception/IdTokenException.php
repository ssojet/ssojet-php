<?php

declare(strict_types=1);

namespace SSOJet\Exception;

/** An ID token failed signature or claim verification. Never trust its claims. */
class IdTokenException extends TokenException
{
}
