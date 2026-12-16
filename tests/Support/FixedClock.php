<?php

declare(strict_types=1);

namespace SSOJet\Tests\Support;

use Psr\Clock\ClockInterface;

final class FixedClock implements ClockInterface
{
    public function __construct(public int $now = 1_700_000_000)
    {
    }

    public function now(): \DateTimeImmutable
    {
        return (new \DateTimeImmutable())->setTimestamp($this->now);
    }

    public function advance(int $seconds): void
    {
        $this->now += $seconds;
    }
}
