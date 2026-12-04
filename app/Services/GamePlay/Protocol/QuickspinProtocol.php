<?php

namespace App\Services\GamePlay\Protocol;

use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Quickspin\QuickspinLibrary;
use App\Services\GamePlay\Quickspin\QuickspinLiveClient;
use App\Services\GamePlay\SpinResult;

/**
 * Quickspin's game server, our side: the client's JSON POSTs to
 * `/quickspin/{session}/engine?<path>`.
 *
 *   /capi/1.0/casino/token/gettoken   a token
 *   /game/rmlogin/                    the recorded login with our balance (cents) and session
 *   /game/play/ {ga, ba}              a new round: stake `ba` cents (a legal bet), a round
 *                                     drawn from the outcome library ({@see QuickspinLibrary}),
 *                                     its whole win paid, its first reply served; while it has
 *                                     not ended, the next `play`s (free spins, picks) are its
 *                                     next replies — no stake
 *   /game/setrestorestate/, /game/gamefinished/, /capi/…/getclientconfig   acknowledged
 *
 * Rounds are recorded at the smallest legal bet and served × ba / that bet (every
 * legal bet is a multiple of it). The balance a reply shows follows the recording's:
 * the round's final balance less what Betboy's still had to credit at that point.
 */
class QuickspinProtocol
{
    public function __construct(private readonly QuickspinLibrary $library) {}

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|object
     */
    public function dispatch(GameContext $context, string $path, array $body, string $session): array|object
    {
        $path = '/'.trim((string) strtok($path, '?'), '/').'/';

        return match (true) {
            str_ends_with($path, '/token/gettoken/') => ['response' => ['remoteusername' => 'player', 'token' => $session, 'replaytoken' => $session,
                'userid' => $session, 'servertime' => time()], 'status' => 'ok'],
            $path === '/game/rmlogin/' => $this->login($context, $session),
            $path === '/game/play/' => $this->play($context, $body),
            // the jackpot meter's display, as Betboy shows it (jackpot spins are settled in the rounds)
            $path === '/game/getjackpot/' => ['jackpots' => ['QS_JACKPOT_1' => ['amount' => 5500000]]],
            str_contains($path, '/getclientconfig') => (object) [],
            $path === '/game/achievements/' => ['errorMessage' => 'Achievements are not supported for this account or login type', 'errorCode' => 515],   // as Betboy
            // anything else (gamefinished, achievements, ping, getbalance …): acknowledged, with the balance
            default => ['updated' => 'true', 'stats' => ['b' => $this->shownBalance($context), 'fm' => 100000, 'currency' => ' ', 'tokens' => 0]],
        };
    }

    /** @return array<string, mixed> */
    private function login(GameContext $context, string $session): array
    {
        // a round still on the books is settled already (paid at the spin): a reload ends it
        $context->statePut(['quickspin' => null]);
        $login = (array) ($this->config($context)['login'] ?? []);
        if (isset($login['refresh']['persistentData'])) {   // the player's meters ({@see meter()})
            $login['refresh']['persistentData'] = self::meters((array) ($context->stateGet('quickspin_meter') ?? []));
        }

        return array_merge($login, ['sid' => $session, 'lastLogin' => time(),
            'stats' => array_merge((array) ($login['stats'] ?? []), ['b' => $this->cents($context->balance()), 'currency' => ' '])]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function play(GameContext $context, array $body): array
    {
        $g = (array) ($context->stateGet('quickspin') ?? []);
        if (($g['queue'] ?? []) !== []) {   // the round in play goes on: already paid
            $ga = (string) ($body['ga'] ?? '');
            if (isset(self::CHOICE[$ga])) {
                $g = $this->choose($context, $g, $ga, (string) ($body[self::CHOICE[$ga]] ?? ''));
            }
            $queue = (array) $g['queue'];
            $reply = (array) array_shift($queue);
            $reqs = (array) ($g['reqs'] ?? []);
            array_shift($reqs);
            $context->statePut(['quickspin' => $queue === [] ? null : array_merge($g, ['queue' => $queue, 'reqs' => $reqs,
                'shown' => isset($reply['win']) ? intdiv((int) $reply['win'], max(1, (int) ($g['factor'] ?? 1))) : (int) ($g['shown'] ?? 0)])]);   // recorded cents

            return $this->shown($context, $reply);
        }

        $cfg = $this->config($context);
        $ba = (int) ($body['ba'] ?? 0);
        $legal = QuickspinLiveClient::legalBets((array) ($cfg['login'] ?? []));
        $base = (int) ($cfg['bet'] ?? min($legal ?: [1]));
        $key = (string) $cfg['game_key'];
        if (is_array($cfg['modes'] ?? null)) {   // a bet mode (Hidden Valley 2's wild mode): its price per bet unit, its own library
            $mode = (int) ($body['wildMode'] ?? 0);
            $price = (int) ($cfg['modes'][$mode] ?? 0);
            if ($price <= 0 || $ba % $price !== 0 || ! in_array(intdiv($ba, $price), $legal, true)) {
                return ['error' => 'Invalid bet', 'errorCode' => 'INVALID_BET'];
            }
            $base = $price * (int) min($legal);
            $key .= "#{$mode}";
        } elseif (! in_array($ba, $legal, true) || $ba % $base !== 0) {
            return ['error' => 'Invalid bet', 'errorCode' => 'INVALID_BET'];
        }
        if (($body['ga'] ?? 'spin') !== 'spin') {
            return ['error' => 'Invalid bet', 'errorCode' => 'INVALID_BET'];
        }
        $stake = round($ba / 100, 2);
        if ($stake > $context->balance() + 1e-9) {
            return ['error' => 'Insufficient funds', 'errorCode' => 'INSUFFICIENT_FUNDS'];
        }
        $factor = intdiv($ba, $base);
        $context->placeBet($stake);
        $budget = min($context->bankAvailable(), $context->maxWin($stake));
        $round = $this->library->pick($key, $context->rtpTarget(), (int) floor($budget * 100 / $factor + 1e-9));
        $replies = array_map(fn (array $s) => (array) json_decode((string) $s['reply'], true), $round->steps);
        $final = (int) (end($replies)['stats']['b'] ?? 0);
        // what Betboy still had to credit at each reply (× the factor), then the reply scaled
        $replies = array_map(fn (array $r) => ['owed' => ($final - (int) ($r['stats']['b'] ?? $final)) * $factor] + self::scale($r, $factor, $ba), $replies);
        $win = round($round->win * $factor / 100, 2);
        $paid = $context->awardWin($win);
        $context->recordRound(new SpinResult($stake, $paid, [], [], 'bet', ['quickspin_round' => $round->id]),
            (string) json_encode(['round' => $round->id, 'ba' => $ba]));

        $first = (array) array_shift($replies);
        $context->statePut(['quickspin' => $replies === [] ? null : ['round' => $round->id, 'lib' => $key, 'queue' => $replies, 'factor' => $factor,
            'win' => $round->win, 'reqs' => array_slice(array_column($round->steps, 'req'), 1), 'shown' => intdiv((int) ($first['win'] ?? 0), $factor)]]);

        return $this->shown($context, $first);
    }

    /**
     * A pick (Prime Zone's choice of free spins): when the player picks another option
     * than the recording did, the rest of the round is a recorded round's that picked
     * theirs — from its pick on; the round pays what was won before the pick plus what
     * that one won after it, the difference settled now.
     *
     * @param  array<string, mixed>  $g
     * @return array<string, mixed>
     */
    private function choose(GameContext $context, array $g, string $ga, string $option): array
    {
        $field = self::CHOICE[$ga];
        $recorded = (array) json_decode((string) (($g['reqs'] ?? [])[0] ?? '{}'), true);
        if ($option === '' || ($recorded['ga'] ?? '') !== $ga || (string) ($recorded[$field] ?? '') === $option) {
            return $g;
        }
        $at = null;
        $other = \App\Models\QuickspinRound::query()->where('game_key', (string) ($g['lib'] ?? $this->config($context)['game_key']))->where('feature', true)
            ->inRandomOrder()->limit(400)->get()->first(function ($r) use ($ga, $field, $option, &$at) {
                foreach ($r->steps as $i => $st) {
                    $q = (array) json_decode((string) $st['req'], true);
                    if (($q['ga'] ?? '') === $ga && (string) ($q[$field] ?? '') === $option) {
                        $at = $i;

                        return true;
                    }
                }

                return false;
            });
        if ($other === null || $at === null) {
            return $g;   // none recorded with that pick: the recording's stands
        }
        $factor = (int) $g['factor'];
        $before = (int) (json_decode((string) $other->steps[$at - 1]['reply'], true)['win'] ?? 0);
        $newWin = (int) ($g['shown'] ?? 0) + ((int) $other->win - $before);   // ours before the pick + theirs after it
        $diff = round(($newWin - (int) $g['win']) * $factor / 100, 2);
        if ($diff > 0) {
            $context->awardWin($diff);
        } elseif ($diff < 0) {
            $context->clawback(-$diff);
        }
        $context->recordRound(new SpinResult(max(0.0, -$diff), max(0.0, $diff), [], [], 'feature'),
            (string) json_encode(['option' => $option, 'swap_to' => $other->id, 'diff' => $diff]));
        $rest = array_map(fn (array $st) => (array) json_decode((string) $st['reply'], true), array_slice($other->steps, $at));
        $final = (int) (end($rest)['stats']['b'] ?? 0);
        $ba = (int) (((array) json_decode((string) $other->steps[0]['req'], true))['ba'] ?? 0) * $factor;

        return array_merge($g, ['win' => $newWin, 'reqs' => array_column(array_slice($other->steps, $at), 'req'),
            'queue' => array_map(fn (array $r) => ['owed' => ($final - (int) ($r['stats']['b'] ?? $final)) * $factor] + self::scale($r, $factor, $ba ?: null), $rest)]);
    }

    /**
     * @param  array<string, mixed>  $reply
     * @return array<string, mixed>
     */
    private function shown(GameContext $context, array $reply): array
    {
        $owed = (int) ($reply['owed'] ?? 0);
        unset($reply['owed']);
        $reply['stats'] = array_merge((array) ($reply['stats'] ?? []), ['b' => max(0, $this->cents($context->balance()) - $owed), 'currency' => ' ']);

        return $this->meter($context, $reply);
    }

    /**
     * A meter carried over from round to round, per bet (Dwarfs Gone Wild's dwarf meter:
     * persistentData {"<ba>": {fsMeter, nFeatures}}) is the player's own: a recorded round's
     * meter is Betboy's at the time. Ours fills by the round's meterIncrement, a level up each
     * time it passes the level's threshold (the client's dwarfThresholds); free spins
     * (chosenFeatures: the levels' features played) leave it where the recording does.
     *
     * @param  array<string, mixed>  $reply
     * @return array<string, mixed>
     */
    private function meter(GameContext $context, array $reply): array
    {
        $thresholds = self::METERS[$this->config($context)['game_key'] ?? ''] ?? null;
        if ($thresholds === null || ! is_array($reply['persistentData'] ?? null) || $reply['persistentData'] === []) {
            return $reply;
        }
        $bet = (string) ($reply['ba'] ?? '');
        $meters = (array) ($context->stateGet('quickspin_meter') ?? []);
        $recorded = (array) reset($reply['persistentData']);
        if (isset($reply['chosenFeatures'])) {
            [$m, $n] = [(int) ($recorded['fsMeter'] ?? 0), (int) ($recorded['nFeatures'] ?? 1)];
        } else {
            [$m, $n] = $meters[$bet] ?? [0, 1];
            $m += (int) ($reply['meterIncrement'] ?? 0);
            while ($n <= count($thresholds) && $m >= $thresholds[$n - 1]) {
                $m -= $thresholds[$n - 1];
                $n++;
            }
        }
        $meters[$bet] = [$m, $n];
        $context->statePut(['quickspin_meter' => $meters]);
        $reply['persistentData'] = self::meters($meters);

        return $reply;
    }

    /**
     * @param  array<string, array{0: int, 1: int}>  $meters
     * @return array<string, array{fsMeter: int, nFeatures: int}>
     */
    private static function meters(array $meters): array
    {
        return array_map(fn (array $v) => ['fsMeter' => (int) $v[0], 'nFeatures' => (int) $v[1]], $meters);
    }

    /** A player's choice in a round: its play (`ga`) → the field carrying it (Prime Zone selects, Hidden Valley 2 picks). */
    private const array CHOICE = ['select' => 'option', 'pick' => 'pick'];

    /** Games with a meter carried over per bet: its thresholds (the client's config). */
    private const array METERS = ['qso_dwarfsgonewild' => [27, 29, 35, 35, 45, 65, 200]];

    /**
     * Money amounts × `$factor`, at any depth: every number whose key names a win
     * (win, spinwin, cumulativeWins, runningTotal, totalWin, …), lists of them, and
     * each winning's amount (["normal", line, amount, positions, symbol, multiplier]).
     *
     * @param  array<mixed>  $node
     * @return array<mixed>
     */
    public static function scale(array $node, int $factor, ?int $ba = null): array
    {
        if ($factor === 1 && $ba === null) {
            return $node;
        }
        foreach ($node as $k => $v) {
            if ($k === 'stats') {
                continue;
            }
            $money = is_string($k) && (stripos($k, 'win') !== false || $k === 'runningTotal') && $k !== 'winnings';
            if ($k === 'ba' && $ba !== null) {
                $node[$k] = is_string($v) ? (string) $ba : $ba;
            } elseif ($money && is_numeric($v) && ! is_bool($v)) {
                $node[$k] = is_float($v + 0) ? round($v * $factor, 2) : (int) $v * $factor;
            } elseif ($money && is_array($v) && array_is_list($v) && $v !== [] && count(array_filter($v, 'is_numeric')) === count($v)) {
                $node[$k] = array_map(fn ($x) => (int) $x * $factor, $v);
            } elseif ($k === 'winnings' && is_array($v)) {
                // [type, line, amount, …] — a "bonus" / "freespins" entry's number is a count of spins, not money
                $node[$k] = array_map(fn ($w) => is_array($w) && array_is_list($w) && isset($w[2]) && is_numeric($w[2])
                    ? (in_array($w[0] ?? null, ['bonus', 'freespins'], true) ? $w : array_replace($w, [2 => (int) $w[2] * $factor]))
                    : (is_array($w) ? self::scale($w, $factor) : $w), $v);
            } elseif (is_array($v)) {
                $node[$k] = self::scale($v, $factor);
            }
        }

        return $node;
    }

    /** The balance a reply shows: less what the round in play still has to show credited. */
    private function shownBalance(GameContext $context): int
    {
        $g = (array) ($context->stateGet('quickspin') ?? []);
        $next = (array) (($g['queue'] ?? [])[0] ?? []);

        return max(0, $this->cents($context->balance()) - (int) ($next['owed'] ?? 0));
    }

    private function cents(float $money): int
    {
        return (int) round(max(0.0, $money) * 100);
    }

    /** @return array<string, mixed> */
    private function config(GameContext $context): array
    {
        return (array) ($context->config()->bonusConfig()['quickspin'] ?? []);
    }
}
