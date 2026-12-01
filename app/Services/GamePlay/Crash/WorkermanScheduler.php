<?php

namespace App\Services\GamePlay\Crash;

use Throwable;
use Workerman\Timer;

/** {@see Scheduler} on game:socket's Workerman event loop. */
final class WorkermanScheduler implements Scheduler
{
    public function now(): float
    {
        return microtime(true) * 1000;
    }

    public function after(float $ms, callable $fn): int
    {
        return (int) Timer::add(max(0.001, $ms / 1000), self::guard($fn), [], false);
    }

    public function every(float $ms, callable $fn): int
    {
        return (int) Timer::add(max(0.001, $ms / 1000), self::guard($fn));
    }

    public function cancel(int $id): void
    {
        Timer::del($id);
    }

    /** A timer callback that throws must not take the socket server down. */
    private static function guard(callable $fn): \Closure
    {
        return static function () use ($fn) {
            try {
                $fn();
            } catch (Throwable $e) {
                report($e);
            }
        };
    }
}
