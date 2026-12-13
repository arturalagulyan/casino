<?php

namespace App\Services\GamePlay\Keno;

/**
 * Keno Austria's game: 20 numbers of 1–80 drawn; a ticket of 1–10 numbers pays
 * its stake × the client's paytable entry for its count of numbers and hits
 * (gmken.js `this.paytable`, shown in the game as "PAYTABLE n NUM"). Its return,
 * by numbers picked: 72–78 %.
 */
final class KenoMath
{
    public const int BALLS = 80;

    public const int DRAWN = 20;

    public const int MAX_PICKS = 10;

    /** [numbers picked - 1][hits - 1] => × the stake (gmken.js, "x3" / "-") */
    public const array PAYTABLE = [
        [3, 0, 0, 0, 0, 0, 0, 0, 0, 0],
        [1, 6, 0, 0, 0, 0, 0, 0, 0, 0],
        [0, 4, 12, 0, 0, 0, 0, 0, 0, 0],
        [0, 2, 6, 10, 0, 0, 0, 0, 0, 0],
        [0, 0, 5, 20, 100, 0, 0, 0, 0, 0],
        [0, 0, 3, 9, 30, 150, 0, 0, 0, 0],
        [0, 0, 2, 4, 20, 50, 500, 0, 0, 0],
        [0, 0, 0, 5, 10, 30, 500, 2000, 0, 0],
        [0, 0, 0, 3, 6, 20, 100, 800, 4000, 0],
        [0, 0, 0, 2, 5, 10, 30, 300, 1000, 5000],
    ];

    /** × the stake for `$picks` numbers with `$hits` of them drawn */
    public static function multiplier(int $picks, int $hits): int
    {
        return $hits < 1 ? 0 : (self::PAYTABLE[$picks - 1][$hits - 1] ?? 0);
    }

    /**
     * @param  list<int>  $picks
     * @param  list<int>  $drawn  in draw order
     * @param  int|null  $balls  only the first this many drawn (null: all)
     */
    public static function hits(array $picks, array $drawn, ?int $balls = null): int
    {
        return count(array_intersect($picks, $balls === null ? $drawn : array_slice($drawn, 0, $balls)));
    }

    /** The stake × the paytable, in cents, rounded down */
    public static function payout(float $stake, int $picks, int $hits): float
    {
        return floor(round($stake * self::multiplier($picks, $hits) * 100, 4)) / 100;
    }

    /**
     * A draw: 20 distinct numbers of 1–80 in the order drawn (CSPRNG).
     *
     * @return list<int>
     */
    public static function draw(): array
    {
        $pool = range(1, self::BALLS);
        for ($i = self::BALLS - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$pool[$i], $pool[$j]] = [$pool[$j], $pool[$i]];
        }

        return array_slice($pool, 0, self::DRAWN);
    }

    /**
     * Valid picks from the client's "1,5,23": 1–10 distinct numbers of 1–80,
     * ascending; null when not.
     *
     * @return list<int>|null
     */
    public static function picks(string $csv): ?array
    {
        $parts = array_map('trim', explode(',', $csv));
        if ($parts === [] || count($parts) > self::MAX_PICKS) {
            return null;
        }
        $nums = [];
        foreach ($parts as $p) {
            if (! preg_match('/^\d{1,2}$/', $p) || (int) $p < 1 || (int) $p > self::BALLS) {
                return null;
            }
            $nums[] = (int) $p;
        }
        if (count(array_unique($nums)) !== count($nums)) {
            return null;
        }
        sort($nums);

        return $nums;
    }

    /**
     * The return of the paytable for `$picks` numbers, as a fraction.
     */
    public static function rtp(int $picks): float
    {
        $all = self::choose(self::BALLS, $picks);
        $r = 0.0;
        for ($h = 1; $h <= $picks; $h++) {
            $r += self::choose(self::DRAWN, $h) * self::choose(self::BALLS - self::DRAWN, $picks - $h) / $all * self::multiplier($picks, $h);
        }

        return $r;
    }

    private static function choose(int $n, int $k): float
    {
        if ($k < 0 || $k > $n) {
            return 0.0;
        }
        $c = 1.0;
        for ($i = 1; $i <= $k; $i++) {
            $c = $c * ($n - $k + $i) / $i;
        }

        return $c;
    }
}
