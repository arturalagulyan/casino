<?php

namespace App\Services\GamePlay\Protocol;

use App\Models\KonamiRound;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Kkm\KonamiLibrary;
use App\Services\GamePlay\SpinResult;

/**
 * Konami's game server, our side: the Socket.IO events the client emits on
 * `/game`, POSTed by our page's shim as `[event, data]` to /konami/{session};
 * the reply is the list of events the server sends back, `[[event, data], …]`.
 *
 *   open      the recorded open (our credits), then the recorded reels
 *   spin {denom, lines, bet, feature_cost}
 *             stake taken, a round drawn from the outcome library
 *             ({@see KonamiLibrary}), its whole win paid; its spin reply served
 *   feature {name, action}   the round's next recorded step (begin, spin…, finish)
 *   feature — a decision the recording made otherwise (a pick of the free-spin
 *             mode `choose {index}`, `choosePick` / `chooseFree`): the rest of the
 *             round is taken from a recorded round that made this decision there,
 *             the difference in its win settled
 *   recall    no history
 *
 * Money: amounts are cents. Rounds are recorded at bet 1, denom 1 cent; served
 * at bet b, denom d every amount is × b·d. `credits` is the balance less the
 * round's win until the round's `finish` (a round without features: its spin).
 */
class KonamiProtocol
{
    /** Money amounts in a reply, at any depth (besides the pays lists). */
    private const array MONEY_KEYS = ['win', '_win', 'total', '_cost', 'baseWin', 'creditAward', 'totalWin'];

    /** Feature actions that are the player's decision. */
    private const array DECISIONS = ['choose', 'choosePick', 'chooseFree'];

    public function __construct(private readonly KonamiLibrary $library) {}

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{0: string, 1: mixed}>
     */
    public function dispatch(GameContext $context, string $event, array $data): array
    {
        return match ($event) {
            'open' => $this->open($context),
            'spin' => $this->spin($context, $data),
            'feature' => $this->feature($context, $data),
            'recall' => [['recall', ['actions' => []]]],
            default => [],
        };
    }

    /** @return list<array{0: string, 1: mixed}> */
    private function open(GameContext $context): array
    {
        $cfg = $this->config($context);
        $context->statePut(['konami' => null]);

        return [['open', array_merge((array) $cfg['open'], ['credits' => $this->cents($context)])], ['reels', $cfg['reels'] ?? []]];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{0: string, 1: mixed}>
     */
    private function spin(GameContext $context, array $data): array
    {
        $cfg = $this->config($context);
        $bet = (array) ($cfg['open']['bet'] ?? []);
        $denom = (int) ($data['denom'] ?? 0);
        $b = (int) ($data['bet'] ?? 0);
        $lines = (int) ($data['lines'] ?? 0);
        $cost = (int) ($cfg['open']['xtra_reward']['cost'] ?? 0);
        if (! in_array($denom, array_map('intval', (array) ($bet['denoms'] ?? [])), true) || ! in_array($b, array_map('intval', (array) ($bet['bets'] ?? [])), true)
            || $lines !== (int) $cfg['lines'] || (int) ($data['feature_cost'] ?? 0) !== $cost) {
            return [['notice', ['slug' => 'fatal', 'message' => 'Invalid bet']]];
        }
        $k = $b * $denom;
        // a spin at bet 1, denom 1 costs what the recording was charged (not always lines + the feature's cost)
        $stake = round((int) ($cfg['stake'] ?? $lines + $cost) * $k / 100, 2);
        if ($stake > $context->balance() + 1e-9) {
            return [['notice', ['slug' => 'credits']]];
        }
        // a round left open (a reload) is over: its win was paid at its spin
        $context->placeBet($stake);
        $budget = min($context->bankAvailable(), $context->maxWin($stake));
        $round = $this->library->pick((string) $cfg['game_key'], $context->rtpTarget(), (int) floor($budget * 100 / $k + 1e-9));
        $paid = $context->awardWin(round($round->win * $k / 100, 2));
        $context->recordRound(new SpinResult($stake, $paid, [], [], 'bet', ['konami_round' => $round->id]),
            (string) json_encode(['round' => $round->id, 'denom' => $denom, 'bet' => $b]));

        $g = ['round' => $round->id, 'next' => 1, 'k' => $k, 'spin_win' => self::spinWin($round), 'shift' => 0, 'last' => null, 'synth' => null];
        $context->statePut(['konami' => count($round->steps) > 1 ? $g : null]);
        $reply = self::scale(self::reply($round, 0), $k);
        $reply['credits'] = $this->cents($context) - self::held($round, 0, $g);

        return [['spin', $reply]];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{0: string, 1: mixed}>
     */
    private function feature(GameContext $context, array $data): array
    {
        $g = $context->stateGet('konami');
        $round = is_array($g) ? KonamiRound::query()->find($g['round']) : null;
        if ($round === null) {
            return [['notice', ['slug' => 'fatal']]];
        }
        $k = (int) $g['k'];
        $action = (string) ($data['action'] ?? '');
        if (is_array($g['synth'])) {   // the player took the pick: the round's finish is ours
            $context->statePut(['konami' => null]);

            return [['feature', array_merge($g['synth'], ['credits' => $this->cents($context)])]];
        }
        $i = (int) $g['next'];
        $want = self::request($round, $i);
        if ($action === 'choosePick' && ($want['action'] ?? null) !== 'choosePick') {
            return $this->pick($context, $round, $g, $data);
        }
        if ($action === 'chooseFree' && ($want['action'] ?? null) !== 'chooseFree' && $g['last'] !== null) {
            // back from the escape to the free games: the recording plays on
            $last = self::reply($round, (int) $g['last']);
            $state = (array) ($last['state'] ?? []);

            return [['feature', ['spins' => $last['spins'] ?? 0, 'spins_aquired' => $last['spins_aquired'] ?? 0,
                'state' => self::scale(array_merge($state, ['timeforJustice' => false, 'picked' => 'free', 'spinsAtQuit' => 0]), $k),
                'name' => $data['name'] ?? 'freespin', 'action' => 'chooseFree', '_cost' => 0,
                'credits' => $this->cents($context) - self::held($round, (int) $g['last'], $g)]]];
        }
        $remap = null;
        if (in_array($action, self::DECISIONS, true) && $action === ($want['action'] ?? null) && ($data['index'] ?? null) !== ($want['index'] ?? null)) {
            $rec = self::reply($round, $i);
            if (isset($rec['selections'], $rec['pickIndex']) && is_int($data['index'] ?? null) && isset($rec['selections'][$data['index']])) {
                $remap = (int) $data['index'];   // a pick-'em: the recorded find, under the item the player picked
            } else {
                [$round, $g] = $this->swap($context, $round, $g, $data);
                $i = (int) $g['next'];
            }
        }
        if (! isset($round->steps[$i])) {   // past the recording: the round is over
            $context->statePut(['konami' => null]);

            return [['feature', ['name' => $data['name'] ?? 'freespin', 'action' => 'finish', 'win' => 0, '_win' => 0, '_close' => true, '_cost' => 0,
                'credits' => $this->cents($context)]]];
        }
        $reply = self::reply($round, $i);
        if ($remap !== null) {
            $sel = $reply['selections'];
            [$sel[$remap], $sel[$reply['pickIndex']]] = [$sel[$reply['pickIndex']], $sel[$remap]];
            $reply['selections'] = $sel;
            $reply['pickIndex'] = $remap;
        }
        $reply = self::scale($reply, $k);
        $done = ! isset($round->steps[$i + 1]);
        if (($reply['action'] ?? '') === 'finish' && isset($reply['_win'])) {
            $reply['_win'] = (int) $reply['_win'] + (int) $g['shift'];
        }
        $g['next'] = $i + 1;
        $g['last'] = $i;
        $context->statePut(['konami' => $done ? null : $g]);
        $reply['credits'] = $this->cents($context) - ($done ? 0 : self::held($round, $i, $g));

        return [['feature', $reply]];
    }

    /**
     * The player takes the pick (Roman Tribune's "justice"), where the recording
     * played its free games on: the prize the server offered there
     * (`roundedPrize` a spin, for the spins left) instead of the rest of them.
     *
     * @param  array<string, mixed>  $g
     * @param  array<string, mixed>  $data
     * @return list<array{0: string, 1: mixed}>
     */
    private function pick(GameContext $context, KonamiRound $round, array $g, array $data): array
    {
        $k = (int) $g['k'];
        $i = (int) $g['next'];
        $last = $g['last'] === null ? [] : self::reply($round, (int) $g['last']);
        $prize = null;   // the offer: the last spin's, or (at the start) the first spin's
        for ($j = $g['last'] === null ? $i : (int) $g['last']; $j < count($round->steps) && $prize === null; $j++) {
            $prize = self::reply($round, $j)['roundedPrize'] ?? null;
        }
        $begin = self::reply($round, 1);
        $spins = (int) ($g['last'] === null ? ($begin['spins'] ?? 0) : ($last['spins'] ?? 0));
        if ($prize === null || $spins <= 0 || ($g['last'] !== null && $spins < 20)) {
            return [['notice', ['slug' => 'fatal']]];
        }
        $sofar = 0;   // the feature's win before the pick
        for ($j = 2; $j <= (int) ($g['last'] ?? 0); $j++) {
            $sofar += (int) (self::reply($round, $j)['win'] ?? 0);
        }
        $award = (int) $prize * $spins;
        $delta = round(($sofar + $award - self::featureWin($round)) * $k / 100, 2);
        $this->settle($context, $delta, $round->id, ['pick' => $round->id, 'award' => $award]);
        $multiplier = $last['state']['multiplier'] ?? $begin['multiplier'] ?? 1;
        $aquired = $last['spins_aquired'] ?? $begin['spins_aquired'] ?? $spins;
        $reply = ['timeforJustice' => false, 'roundedPrize' => $prize, 'creditAward' => $award * $k, 'spinsAtQuit' => $spins,
            'state' => ['multiplier' => $multiplier, 'spins' => 0, 'win' => ($sofar + $award) * $k, 'spins_aquired' => $aquired, 'max_spins' => 0,
                'timeforJustice' => true, 'picked' => 'credits', 'spinsAtQuit' => $spins, 'timeForJustice' => false, 'aquired_spins' => 0],
            'name' => $data['name'] ?? 'freespin', 'action' => 'choosePick', '_cost' => 0];
        $spinWin = (int) $g['spin_win'] * $k;
        $g['synth'] = ['win' => ($sofar + $award) * $k, 'name' => $reply['name'], 'action' => 'finish', '_win' => $spinWin + ($sofar + $award) * $k,
            '_close' => true, '_cost' => 0];
        $context->statePut(['konami' => $g]);
        $reply['credits'] = $this->cents($context) - $spinWin;

        return [['feature', $reply]];
    }

    /**
     * The rest of the round from a recorded round that made the player's
     * decision at this point, its win settled against the one paid.
     *
     * @param  array<string, mixed>  $g
     * @param  array<string, mixed>  $data
     * @return array{0: KonamiRound, 1: array<string, mixed>}
     */
    private function swap(GameContext $context, KonamiRound $round, array $g, array $data): array
    {
        $cfg = $this->config($context);
        $k = (int) $g['k'];
        $budget = $context->bankAvailable() + self::featureWin($round) * $k / 100;   // what the feature may pay
        $candidates = [];
        foreach (KonamiRound::query()->where('game_key', $cfg['game_key'])->where('feature', true)->whereIn('mode', ['', 'pool'])->get() as $r) {
            foreach (array_keys($r->steps) as $j) {
                $req = self::request($r, $j);
                if ($j > 0 && ($req['action'] ?? null) === ($data['action'] ?? null) && ($req['index'] ?? null) === ($data['index'] ?? null)) {
                    $candidates[] = [$r, $j];
                    break;
                }
            }
        }
        if ($candidates === []) {
            return [$round, $g];   // never recorded: the recording's own outcome
        }
        $fits = array_values(array_filter($candidates, fn ($c) => self::featureWin($c[0]) * $k / 100 <= $budget)) ?: $candidates;
        [$new, $at] = $fits[random_int(0, count($fits) - 1)];
        // the trigger spin the player saw stays; the feature's win is the new round's
        $this->settle($context, round((self::featureWin($new) - self::featureWin($round)) * $k / 100, 2), $new->id, ['swap' => [$round->id, $new->id]]);
        $g = array_merge($g, ['round' => $new->id, 'next' => $at, 'shift' => ((int) $g['spin_win'] - self::spinWin($new)) * $k]);

        return [$new, $g];
    }

    /** @param array<string, mixed> $note */
    private function settle(GameContext $context, float $delta, int $roundId, array $note): void
    {
        if ($delta > 0) {
            $delta = $context->awardWin($delta);
        } elseif ($delta < 0) {
            $context->clawback(-$delta);
        }
        if ($delta != 0) {
            $context->recordRound(new SpinResult(0.0, max(0.0, $delta), [], [], 'feature', ['konami_round' => $roundId]),
                (string) json_encode($note + ['delta' => $delta]));
        }
    }

    /**
     * Cents of the round's win the recorded server still held back from
     * `credits` at step `$i` (all of it until the feature's finish), served at × k.
     *
     * @param  array<string, mixed>  $g
     */
    private static function held(KonamiRound $round, int $i, array $g): int
    {
        $final = (int) (self::reply($round, count($round->steps) - 1)['credits'] ?? 0);
        $now = (int) (self::reply($round, $i)['credits'] ?? $final);

        return max(0, ($final - $now) * (int) $g['k'] + ($i > 0 ? (int) $g['shift'] : 0));
    }

    /** @return array<string, mixed> */
    private static function reply(KonamiRound $round, int $i): array
    {
        return (array) json_decode((string) ($round->steps[$i]['reply'] ?? '{}'), true);
    }

    /** @return array<string, mixed> the data the step's request sent */
    private static function request(KonamiRound $round, int $i): array
    {
        return (array) (json_decode((string) ($round->steps[$i]['req'] ?? '[]'), true)[1] ?? []);
    }

    private static function spinWin(KonamiRound $round): int
    {
        return (int) (self::reply($round, 0)['win'] ?? 0);
    }

    /** A recorded round's win beyond its trigger spin's own. */
    private static function featureWin(KonamiRound $round): int
    {
        return $round->win - self::spinWin($round);
    }

    private function cents(GameContext $context): int
    {
        return (int) round($context->balance() * 100);
    }

    /**
     * Every money amount × `$k`, at any depth — and the amount (3rd entry) of
     * each `pays` list entry.
     *
     * @param  array<mixed>  $node
     * @return array<mixed>
     */
    public static function scale(array $node, int $k): array
    {
        if ($k === 1) {
            return $node;
        }
        foreach ($node as $key => $v) {
            if ($key === 'pays' && is_array($v)) {
                foreach ($v as $i => $p) {
                    if (is_array($p) && array_is_list($p) && isset($p[2]) && is_numeric($p[2])) {
                        $node[$key][$i][2] = (int) round($p[2] * $k);
                    }
                }
            } elseif (is_array($v)) {
                $node[$key] = self::scale($v, $k);
            } elseif (is_string($key) && in_array($key, self::MONEY_KEYS, true) && is_numeric($v) && ! is_bool($v)) {
                $node[$key] = (int) round((float) $v * $k);
            }
        }

        return $node;
    }

    /** @return array<string, mixed> */
    private function config(GameContext $context): array
    {
        return (array) ($context->config()->bonusConfig()['konami'] ?? []);
    }
}
