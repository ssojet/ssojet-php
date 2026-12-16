<?php

declare(strict_types=1);

namespace SSOJet\Http;

/** Waits between retries. Replaceable so tests do not sleep. */
interface Sleeper
{
    public function sleep(float $seconds): void;
}
