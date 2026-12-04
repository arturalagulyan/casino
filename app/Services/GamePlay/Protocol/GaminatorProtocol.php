<?php

namespace App\Services\GamePlay\Protocol;

use App\Services\GamePlay\Engine\SlotEngine;
use App\Services\GamePlay\Gaminator\GaminatorLibrary;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\SpinResult;

/**
 * Gaminator's game server, our side: the client's commands, as it GETs them
 * from `/gaminator/{session}/spin?params={"command":…,"params":{…}}`.
 *
 *   init      the recorded init with our balance (cents)
 *   spin      {betlines, coinsperline}: stake taken, a round drawn from the
 *             outcome library ({@see GaminatorLibrary}) and its whole win paid;
 *             its first reply served — its free games are the next `spin`s
 *             (no stake), the last of them showing the free games' total banked
 *   double    double or nothing on the win not yet collected ({@see SlotEngine::gamble})
 *   collect   the win banked (already paid — the balance shown catches up)
 *
 * Money is in cents: the client's bets are cents a line; rounds are recorded at
 * 1 cent a line on every line and served × the bet a line, on fewer lines with
 * {@see self::onLines()}.
 */
class GaminatorProtocol
{
    public function __construct(private readonly GaminatorLibrary $library) {}

    /**
     * @param  array<string, mixed>  $params
     * @return array{command: string, params: array<string, mixed>|object, error: int}
     */
    public function dispatch(GameContext $context, string $cmd, array $params): array
    {
        $reply = match ($cmd) {
            'init' => $this->init($context),
            'spin' => $this->spin($context, $params),
            'double' => $this->double($context),
            'collect' => $this->collect($context),
            default => null,
        };
        if ($reply === null || isset($reply['error'])) {
            return ['command' => $cmd, 'params' => (object) [], 'error' => 1];
        }

        return ['command' => $cmd, 'params' => $reply, 'error' => 0];
    }

    /** @return array<string, mixed> */
    private function init(GameContext $context): array
    {
        // a round still on the books is settled already (its win paid at the spin): a
        // reload ends it — the balance shown is simply the balance
        $context->statePut(['gaminator' => null]);
        $init = array_diff_key((array) ($this->config($context)['init'] ?? []), ['freespins_left' => 1, 'freespins_played' => 1, 'freespins_win' => 1, 'special' => 1]);

        return array_merge($init, ['balance' => $this->cents($context->balance()), 'win' => 0, 'serverTime' => time(),
            'bets' => implode(',', $this->bets($context)), 'defaultLines' => $this->lines($context)]);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function spin(GameContext $context, array $params): array
    {
        $g = (array) ($context->stateGet('gaminator') ?? []);
        if (($g['queue'] ?? []) !== []) {   // a free game of the round in play: already paid
            $queue = (array) $g['queue'];
            $reply = (array) array_shift($queue);
            $context->statePut(['gaminator' => array_merge($g, ['queue' => $queue])]);

            $banked = $queue === [] && ($g['free'] ?? true);   // free games bank with their last; a respun win waits to be collected

            return $this->shown($context, $reply, $banked ? 0.0 : (float) $g['pending'], $banked);
        }

        $lines = (int) ($params['betlines'] ?? 0);
        $coins = (int) ($params['coinsperline'] ?? 0);
        if ($lines < 1 || $lines > $this->lines($context) || ! in_array($coins, $this->bets($context), true)) {
            return ['error' => 'Invalid bet'];
        }
        $stake = round($lines * $coins / 100, 2);
        if ($stake > $context->balance() + 1e-9) {
            return ['error' => 'Not enough money'];
        }
        $context->placeBet($stake);
        $budget = min($context->bankAvailable(), $context->maxWin($stake));
        $round = $this->library->pick((string) $this->config($context)['game_key'], $context->rtpTarget(), (int) floor($budget * 100 / $coins + 1e-9));
        $replies = array_map(fn (array $s) => (array) (json_decode((string) $s['reply'], true)['params'] ?? []), $round->steps);
        [$replies, $cents] = self::onLines($replies, $lines, $this->lines($context));
        $replies = array_map(fn (array $r) => self::scale($r, $coins), $replies);
        $win = round($cents * $coins / 100, 2);
        $paid = $context->awardWin($win);
        $context->recordRound(new SpinResult($stake, $paid, [], [], 'bet', ['gaminator_round' => $round->id]),
            (string) json_encode(['round' => $round->id, 'lines' => $lines, 'coins' => $coins]));

        $first = (array) array_shift($replies);
        // free games bank their total with the last; a plain win (respins included) waits to be collected
        $free = (bool) array_filter($round->steps, fn (array $st) => str_contains((string) $st['reply'], '"freespins'));
        // a plain win waits to be collected (or doubled); free games bank their total with the last
        $context->statePut(['gaminator' => ['round' => $round->id, 'queue' => $replies, 'pending' => $win, 'free' => $free,
            'collectable' => $free ? 0.0 : $win]]);

        return $this->shown($context, $first, $win, false);
    }

    /** @return array<string, mixed> */
    private function double(GameContext $context): array
    {
        $g = (array) ($context->stateGet('gaminator') ?? []);
        $amount = (float) ($g['collectable'] ?? 0);
        if ($amount <= 0 || ($g['queue'] ?? []) !== []) {
            return ['error' => 'No win to double'];
        }
        $won = app(SlotEngine::class)->gamble($context, $amount)['won'];
        $won ? $context->awardWin($amount) : $context->clawback($amount);
        $context->recordRound(new SpinResult($won ? 0.0 : $amount, $won ? $amount * 2 : 0.0, [], [], 'gamble'),
            (string) json_encode(['gamble' => $won ? 'won' : 'lost', 'amount' => $amount]));
        $now = $won ? round($amount * 2, 2) : 0.0;
        $context->statePut(['gaminator' => $won ? array_merge($g, ['pending' => $now, 'collectable' => $now]) : null]);

        return ['balance' => $this->cents($context->balance() - $now), 'win' => $this->cents($now)];
    }

    /** @return array<string, mixed> */
    private function collect(GameContext $context): array
    {
        $g = (array) ($context->stateGet('gaminator') ?? []);
        if (($g['queue'] ?? []) === []) {
            $context->statePut(['gaminator' => null]);
        }

        return ['balance' => $this->cents($context->balance() - (($g['queue'] ?? []) === [] ? 0.0 : (float) ($g['pending'] ?? 0)))];
    }

    /**
     * A reply as the client is to see it: the balance less what is not banked yet
     * (`$pending`); a plain win stays collectable, free games' last reply banks all.
     *
     * @param  array<string, mixed>  $reply
     * @return array<string, mixed>
     */
    private function shown(GameContext $context, array $reply, float $pending, bool $last): array
    {
        if ($last) {
            $context->statePut(['gaminator' => null]);
        }

        return array_merge($reply, ['balance' => $this->cents($context->balance() - $pending)]);
    }

    /**
     * A recorded round (its spin replies, every line, 1 cent a line) as `$lines`
     * of `$all` lines play it: line wins on those lines only; a scatter win (on
     * the total bet), a chest prize and an expanding symbol's win (every line alike) × lines/all;
     * each reply's win and the free games' running total recomputed. Returns
     * the replies and the round's total, cents.
     *
     * @param  list<array<string, mixed>>  $replies
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    public static function onLines(array $replies, int $lines, int $all): array
    {
        $total = 0;
        $running = 0;
        foreach ($replies as $i => $r) {
            $win = 0;
            if (is_array($r['linesDetail'] ?? null)) {
                $kept = array_filter($r['linesDetail'], fn ($d, $k) => (int) preg_replace('/\D/', '', (string) $k) <= $lines, ARRAY_FILTER_USE_BOTH);
                foreach ($kept as $d) {
                    $win += (int) ($d['win'] ?? 0);
                }
                $r['linesDetail'] = $kept === [] ? 0 : $kept;
            }
            if (isset($r['scatterWin'])) {
                $r['scatterWin'] = (string) intdiv((int) $r['scatterWin'] * $lines, max(1, $all));
                $win += (int) $r['scatterWin'];
            }
            if (is_array($r['chests'] ?? null)) {   // Sharky's treasure chests: a prize on the total bet
                foreach ($r['chests'] as $k => $c) {
                    if (is_array($c) && isset($c['wins'])) {   // one prize, or several: "225,90"
                        $prizes = array_map(fn ($w) => intdiv((int) $w * $lines, max(1, $all)), explode(',', (string) $c['wins']));
                        $r['chests'][$k]['wins'] = implode(',', $prizes);
                        $win += array_sum($prizes);
                    }
                }
            }
            if (isset($r['bonus']) && is_numeric($r['bonus'])) {   // Magic Money: a prize of `bonus` × the total bet (a multiplier — not scaled)
                $win += (int) $r['bonus'] * $lines;
            }
            if (isset($r['reelsLinesWin'])) {
                $every = is_array($r['reelsLines'] ?? null) ? count($r['reelsLines']) : $all;
                $kept = is_array($r['reelsLines'] ?? null)
                    ? array_filter($r['reelsLines'], fn ($d, $k) => (int) preg_replace('/\D/', '', (string) $k) <= $lines, ARRAY_FILTER_USE_BOTH) : [];
                $r['reelsLinesWin'] = (string) intdiv((int) $r['reelsLinesWin'] * count($kept), max(1, $every));
                if (isset($r['reelsLines'])) {
                    $r['reelsLines'] = $kept;
                }
                $win += (int) $r['reelsLinesWin'];
            }
            // after a respun spin (respinReel): a respin with no line wins of its own carries the
            // respun spin's win on; one with wins of its own adds them — the respun win is paid too
            if ($i > 0 && ! empty($replies[$i - 1]['respinReel'])) {
                if ($win === 0 && (int) ($r['win'] ?? 0) > 0) {
                    $win = (int) $replies[$i - 1]['win'];
                } else {
                    $total += (int) $replies[$i - 1]['win'];
                    $running += (int) $replies[$i - 1]['win'];
                    $shownWin = max($win, (int) $replies[$i - 1]['win']);   // the reply shows the larger; both are paid
                }
            }
            if (isset($r['initialWin']) && (int) ($r['mult'] ?? 0) > 0) {   // a multiplied win: before the multiplier
                $r['initialWin'] = intdiv($win, (int) $r['mult']);
            }
            $r['win'] = $shownWin ?? $win;
            unset($shownWin);
            // a respun spin's win is settled by the reply after it (above)
            if (empty($r['respinReel']) || ! isset($replies[$i + 1])) {
                $total += $win;
                $running += $win;
            }
            if (array_key_exists('freespins_win', $r)) {
                $r['freespins_win'] = $running;
            }
            $r['betlines'] = $lines;
            $replies[$i] = $r;
        }

        return [array_values($replies), $total];
    }

    /**
     * Cents amounts × the bet a line (`$coins`), strings kept strings.
     *
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    public static function scale(array $r, int $coins): array
    {
        $x = fn ($v) => is_string($v) ? (string) ((int) $v * $coins) : (int) $v * $coins;
        foreach (['win', 'scatterWin', 'reelsLinesWin', 'freespins_win', 'initialWin'] as $k) {
            if (isset($r[$k])) {
                $r[$k] = $x($r[$k]);
            }
        }
        if (is_array($r['linesDetail'] ?? null)) {
            foreach ($r['linesDetail'] as $k => $d) {
                if (isset($d['win'])) {
                    $r['linesDetail'][$k]['win'] = $x($d['win']);
                }
            }
        }
        if (is_array($r['chests'] ?? null)) {
            foreach ($r['chests'] as $k => $c) {
                if (is_array($c) && isset($c['wins'])) {
                    $r['chests'][$k]['wins'] = implode(',', array_map(fn ($w) => (int) $w * $coins, explode(',', (string) $c['wins'])));
                }
            }
        }
        $r['coinsperline'] = $coins;

        return $r;
    }

    private function cents(float $money): int
    {
        return (int) round(max(0.0, $money) * 100);
    }

    /** @return array<string, mixed> */
    private function config(GameContext $context): array
    {
        return (array) ($context->config()->bonusConfig()['gaminator'] ?? []);
    }

    private function lines(GameContext $context): int
    {
        return max(1, (int) ($this->config($context)['lines'] ?? 1));
    }

    /** @return list<int> cents a line */
    private function bets(GameContext $context): array
    {
        return array_values(array_map('intval', (array) ($this->config($context)['bets'] ?? [1])));
    }
}
