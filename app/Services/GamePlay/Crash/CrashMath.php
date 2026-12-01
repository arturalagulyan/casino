<?php

namespace App\Services\GamePlay\Crash;

/**
 * The maths of a crash round, the way Betboy's crash servers run it.
 *
 * The multiplier climbs as m(t) = e^(K·t) (t in seconds) — fitted on Betboy's
 * Aviator, JetX and Rocketman streams, all three the same curve (2× at ~7 s,
 * 10× at ~23 s). The crash point X is drawn with P(X ≥ x) = r / x (r the target
 * return, x ≥ 1): whatever multiplier a player cashes out at, the bet returns
 * exactly r — the shop's RTP holds for every strategy. A draw below 1 is an
 * instant crash at 1.00 (probability 1 − r).
 */
final class CrashMath
{
    /** growth rate of the multiplier, per second */
    public const float K = 0.0993;

    /** the highest crash point ever drawn */
    public const float CEILING = 10000.0;

    /** The multiplier `ms` milliseconds into the flight, 2 decimals (floored). */
    public static function at(float $ms): float
    {
        return self::floor2(exp(self::K * max(0.0, $ms) / 1000));
    }

    /** Milliseconds into the flight at which the multiplier reaches `x`. */
    public static function msFor(float $x): float
    {
        return $x <= 1.0 ? 0.0 : log($x) * 1000 / self::K;
    }

    /**
     * A crash point for a target return of `rtp` %, no higher than `cap`
     * (what the bank / max-win rule allows the bets in play to reach).
     */
    public static function draw(float $rtp, float $cap = self::CEILING, ?float $u = null): float
    {
        $r = max(0.0, min(1.0, $rtp / 100));
        $u ??= mt_rand() / (mt_getrandmax() + 1);
        $x = $u >= 1.0 ? self::CEILING : $r / (1 - $u);
        if ($x < 1.0) {
            return 1.0;
        }

        return max(1.0, min(self::floor2($x), self::floor2(max(1.0, $cap)), self::CEILING));
    }

    public static function floor2(float $x): float
    {
        return floor($x * 100 + 1e-7) / 100;
    }
}
