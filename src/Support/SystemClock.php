<?php

declare(strict_types=1);

namespace SSOJet\Support;

use Psr\Clock\ClockInterface;

/** The real clock. Tests inject a fixed PSR-20 clock instead. */
final class SystemClock implements ClockInterface
{
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }
}
