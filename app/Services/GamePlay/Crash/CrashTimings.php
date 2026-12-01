<?php

namespace App\Services\GamePlay\Crash;

/** How long a client's rounds take bets, how long they rest after a crash, how often they tick. */
final class CrashTimings
{
    public function __construct(
        public readonly float $betting = 5000,
        public readonly float $pause = 3500,
        public readonly float $tick = 100,
        public readonly float $heartbeat = 10000,
    ) {}
}
