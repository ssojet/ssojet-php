<?php

declare(strict_types=1);

namespace SSOJet\Exception;

/** A webhook request was missing headers, too old, or carried no valid signature. Reject it. */
class WebhookVerificationException extends SSOJetException
{
}
