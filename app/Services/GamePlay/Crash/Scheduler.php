<?php

namespace App\Services\GamePlay\Crash;

/**
 * Timers and the clock a crash table runs on: Workerman's event loop in
 * game:socket ({@see WorkermanScheduler}), a hand-cranked one in tests.
 */
interface Scheduler
{
    /** Milliseconds, monotonic enough for one table. */
    public function now(): float;

    /** Run `$fn` once after `$ms`; returns a handle for {@see cancel()}. */
    public function after(float $ms, callable $fn): int;

    /** Run `$fn` every `$ms`; returns a handle for {@see cancel()}. */
    public function every(float $ms, callable $fn): int;

    public function cancel(int $id): void;
}
