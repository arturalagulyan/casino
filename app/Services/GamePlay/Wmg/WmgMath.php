<?php

namespace App\Services\GamePlay\Wmg;

use RuntimeException;

/**
 * A WMG slot's line maths, as its client holds it (ReelBandsModel.js, PrizeData.js):
 * five reel bands (stop = the top row's index; the window is stop, stop+1, stop+2),
 * ten win lines (the first 5 played below the fourth stake, all 10 from it up), a
 * prize table per stake (10 symbols × 3, 4, 5 in a row), symbol 8 wild, 10 the scatter.
 *
 * Checked against thousands of Betboy replies (wmg:fetch): a line pays its symbol's run
 * from the left, the wild standing in for any symbol but the scatter — or the wilds'
 * own run when that pays at least as much. Three or more scatters (counted once a reel)
 * on spin 2 start the bonus. Betboy's server also steers some rounds ("FPL": spin 1 wins
 * withheld, spin 2 wins doubled) — those replies are served as recorded; this is the
 * plain rule, used for whatever was not recorded (a player's own holds, lines 6–10,
 * Four Fowl Play's extra hands).
 */
class WmgMath
{
    public const int WILD = 8;

    public const int SCATTER = 10;

    /**
     * The family's prize table (every client's PrizeData.js holds this one) — for Four Fowl
     * Play, whose compiled client keeps none
     */
    public const array FAMILY_PRIZES = [
        [50, 100, 500, 50, 100, 500, 50, 100, 500, 50, 100, 1000, 50, 100, 1000, 50, 250, 1250, 100, 250, 1250, 250, 1250, 2500, 500, 2000, 2500, 0, 0, 0],
        [100, 200, 1000, 100, 200, 1000, 100, 200, 1000, 100, 200, 2000, 100, 200, 2000, 200, 500, 2500, 200, 500, 2500, 500, 2500, 5000, 1000, 4000, 5000, 0, 0, 0],
        [200, 400, 2000, 200, 400, 2000, 200, 400, 2000, 200, 400, 4000, 200, 400, 4000, 400, 1000, 5000, 400, 1000, 5000, 1000, 5000, 10000, 2000, 8000, 10000, 0, 0, 0],
        [200, 400, 2000, 200, 400, 2000, 200, 400, 2000, 200, 400, 4000, 200, 400, 4000, 400, 1000, 5000, 400, 1000, 5000, 1000, 5000, 10000, 2500, 10000, 20000, 0, 0, 0],
        [400, 800, 4000, 400, 800, 4000, 400, 800, 4000, 400, 800, 8000, 400, 800, 8000, 800, 2000, 10000, 800, 2000, 10000, 2000, 10000, 20000, 5000, 20000, 50000, 0, 0, 0],
        [800, 1600, 8000, 800, 1600, 8000, 800, 1600, 8000, 800, 1600, 16000, 800, 1600, 16000, 1600, 4000, 20000, 1600, 4000, 20000, 4000, 20000, 40000, 10000, 50000, 100000, 0, 0, 0],
    ];

    /** Every WMG client's stakes (cents), the prize table's rows in order */
    public const array STAKES = [25, 50, 100, 200, 400, 800];

    /**
     * @param  list<list<int>>  $reels
     * @param  list<list<int>>  $lines  row (0–2) per reel
     * @param  list<list<int>>  $prizes  per stake: 30 values, symbol s's 3/4/5 at (s-1)*3 + n-3
     */
    public function __construct(public readonly array $reels, public readonly array $lines, public readonly array $prizes) {}

    /** @param array{reels: list<list<int>>, lines: list<list<int>>, prizes: list<list<int>>} $config */
    public static function fromConfig(array $config): self
    {
        return new self($config['reels'], $config['lines'], $config['prizes']);
    }

    /** @return array{reels: list<list<int>>, lines: list<list<int>>, prizes: list<list<int>>} */
    public function toConfig(): array
    {
        return ['reels' => $this->reels, 'lines' => $this->lines, 'prizes' => $this->prizes];
    }

    /**
     * From the client's own sources, as text (never run): `js/models/ReelBandsModel.js`
     * and `js/data/PrizeData.js` of the separate-file clients, or the compiled `js/main.js`
     * of Four Fowl Play (band array `ie`, lines `Je`; its prizes are the family's, given).
     *
     * @param  list<list<int>>|null  $prizes
     */
    public static function fromClient(string $dir, ?array $prizes = null): self
    {
        $dir = rtrim($dir, '/');
        if (is_file("{$dir}/js/models/ReelBandsModel.js")) {
            $rb = (string) file_get_contents("{$dir}/js/models/ReelBandsModel.js");
            if (! preg_match('/ReelBandsSymbols=\{([^}]*)\}/', $rb, $m)) {
                throw new RuntimeException('ReelBandsModel.js: no ReelBandsSymbols');
            }
            preg_match_all('/(\w+):(\d+)/', $m[1], $pairs, PREG_SET_ORDER);
            $symbols = [];
            foreach ($pairs as [, $name, $id]) {
                $symbols[$name] = (int) $id;
            }
            $reels = [];
            for ($i = 1; $i <= 5; $i++) {
                if (! preg_match('/REEL_BAND_'.$i.'=\[([^\]]*)\]/', $rb, $b)) {
                    throw new RuntimeException("ReelBandsModel.js: no REEL_BAND_{$i}");
                }
                $reels[] = array_map(function (string $s) use ($symbols) {
                    $s = trim($s);

                    return ctype_digit($s) ? (int) $s : ($symbols[substr($s, strrpos($s, '.') + 1)] ?? throw new RuntimeException("unknown symbol {$s}"));
                }, explode(',', $b[1]));
            }
            $lines = json_decode((string) (preg_match('/_WINLINES=(\[\[[\d,\[\]]*\]\])/', $rb, $l) ? $l[1] : ''), true);
            $pd = (string) file_get_contents("{$dir}/js/data/PrizeData.js");
            $prizes ??= self::jsArray($pd, 'PRIZES');
        } else {
            $js = (string) file_get_contents("{$dir}/js/main.js");
            if (! preg_match('/\bie = (\[\s*\[[\d,\s\[\]]*\]\s*\])/', $js, $b) || ! preg_match('/\bJe = (\[\s*\[[\d,\s\[\]]*\]\s*\])/', $js, $l)) {
                throw new RuntimeException('main.js: no reel bands / win lines');
            }
            $reels = json_decode($b[1], true);
            $lines = json_decode($l[1], true);
            $prizes ??= self::FAMILY_PRIZES;
        }
        if (! is_array($reels) || count($reels) !== 5 || ! is_array($lines) || count($lines) !== 10 || ! is_array($prizes) || $prizes === []) {
            throw new RuntimeException("{$dir}: reel bands, lines or prizes not as expected");
        }

        return new self($reels, $lines, $prizes);
    }

    /**
     * A JS array literal `NAME=[…]` (numbers, 1e3 notation) out of a script's text.
     *
     * @return list<mixed>
     */
    public static function jsArray(string $js, string $name): array
    {
        if (! preg_match('/\b'.preg_quote($name, '/').'=\[/', $js, $m, PREG_OFFSET_CAPTURE)) {
            throw new RuntimeException("no {$name}");
        }
        $start = $m[0][1] + strlen($m[0][0]) - 1;
        $depth = 0;
        for ($i = $start, $n = strlen($js); $i < $n; $i++) {
            $depth += $js[$i] === '[' ? 1 : ($js[$i] === ']' ? -1 : 0);
            if ($depth === 0) {
                break;
            }
        }
        $body = (string) preg_replace_callback('/\d+(?:\.\d+)?e\d+/', fn ($x) => (string) (int) (float) $x[0], substr($js, $start, $i - $start + 1));
        $out = json_decode($body, true);
        if (! is_array($out)) {
            throw new RuntimeException("{$name} is not an array literal");
        }

        return $out;
    }

    /** The prize-table row of a stake per hand (cents) */
    public static function stakeIndex(int $stake): int
    {
        $i = array_search($stake, self::STAKES, true);
        if ($i === false) {
            throw new RuntimeException("not a WMG stake: {$stake}");
        }

        return $i;
    }

    public static function lineCount(int $stake): int
    {
        return self::stakeIndex($stake) >= 3 ? 10 : 5;
    }

    /** @return list<list<int>> per reel, its three rows */
    public function window(array $stops): array
    {
        $w = [];
        foreach ($this->reels as $i => $band) {
            $n = count($band);
            $w[] = [$band[((int) $stops[$i]) % $n], $band[((int) $stops[$i] + 1) % $n], $band[((int) $stops[$i] + 2) % $n]];
        }

        return $w;
    }

    /** Symbols along a line (1-based id) */
    public function lineSymbols(array $window, int $line): array
    {
        return array_map(fn (int $reel) => $window[$reel][$this->lines[$line - 1][$reel]], range(0, 4));
    }

    /**
     * Line wins on a window at a stake, lines `$from`–`$to` (1-based).
     *
     * @return list<array{line: int, count: int, win: int, symbol: int}>
     */
    public function lineWins(array $stops, int $stake, int $from = 1, ?int $to = null): array
    {
        $row = $this->prizes[self::stakeIndex($stake)];
        $window = $this->window($stops);
        $out = [];
        for ($line = $from; $line <= ($to ?? self::lineCount($stake)); $line++) {
            $best = null;
            foreach ($this->runs($this->lineSymbols($window, $line)) as [$symbol, $count]) {
                $pay = $count >= 3 ? (int) ($row[($symbol - 1) * 3 + $count - 3] ?? 0) : 0;
                if ($pay > 0 && ($best === null || $pay > $best['win'] || ($pay === $best['win'] && $symbol === self::WILD))) {
                    $best = ['line' => $line, 'count' => $count, 'win' => $pay, 'symbol' => $symbol];
                }
            }
            if ($best !== null) {
                $out[] = $best;
            }
        }

        return $out;
    }

    /**
     * The runs a line can pay: the wilds' own from the left, and the first other symbol's
     * with the wilds standing in.
     *
     * @param  list<int>  $symbols
     * @return list<array{0: int, 1: int}>
     */
    private function runs(array $symbols): array
    {
        $runs = [];
        $wilds = 0;
        while ($wilds < 5 && $symbols[$wilds] === self::WILD) {
            $wilds++;
        }
        if ($wilds > 0) {
            $runs[] = [self::WILD, $wilds];
        }
        $symbol = $symbols[$wilds] ?? null;
        if ($symbol !== null && $symbol !== self::SCATTER) {
            $n = $wilds;
            while ($n < 5 && ($symbols[$n] === $symbol || $symbols[$n] === self::WILD)) {
                $n++;
            }
            $runs[] = [$symbol, $n];
        }

        return $runs;
    }

    /** Reels showing the scatter */
    public function scatters(array $stops): int
    {
        return count(array_filter($this->window($stops), fn (array $rows) => in_array(self::SCATTER, $rows, true)));
    }

    /** The prize-table entry a win of `$count` `$symbol` pays at a stake */
    public function prize(int $symbol, int $count, int $stake): int
    {
        return (int) ($this->prizes[self::stakeIndex($stake)][($symbol - 1) * 3 + $count - 3] ?? 0);
    }

    /**
     * The symbol a recorded line win paid for — its run of `$count` from the left on `$line`
     * (the wilds' own when the line starts with that many).
     */
    public function paidSymbol(array $stops, int $line, int $count): int
    {
        $symbols = array_slice($this->lineSymbols($this->window($stops), $line), 0, $count);
        $other = array_values(array_filter($symbols, fn (int $s) => $s !== self::WILD));

        return $other[0] ?? self::WILD;
    }
}
