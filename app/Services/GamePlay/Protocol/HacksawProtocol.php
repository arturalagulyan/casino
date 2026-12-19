<?php

namespace App\Services\GamePlay\Protocol;

use App\Models\HacksawRound;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Hacksaw\HacksawLibrary;
use App\Services\GamePlay\Hacksaw\HacksawLiveClient;
use App\Services\GamePlay\SpinResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Hacksaw Gaming's RGS, our side — what the client calls on its `env`
 * (/hacksaw/{session}/…):
 *
 *   POST play/authenticate    the recorded setup (bet levels, bonus games…), our balance
 *   GET  meta/gameInfo        the recorded rules data (reel sets, paytable)
 *   POST play/bet {bets: [{betAmount[, buyBonus]}]}   stake taken (betAmount cents, × the
 *                             bonus game's betCostMultiplier when bought), a round drawn
 *                             from the outcome library ({@see HacksawLibrary}), its whole
 *                             win paid; its first recorded reply served
 *   POST play/bet {roundId, continueInstructions: {action}}   the round's next recorded
 *                             reply — the action must be the one recorded (the win
 *                             presentation done, or the choice the recording made)
 *   POST play/balance, gameLaunch, keepAlive, gameError, endSession…   our balance / an ack
 *
 * Money: cents. Rounds are recorded at the smallest bet level; served at bet b
 * every amount is × b / recorded. A reply's balance is ours, as far before the
 * round's end as the recording's was (`wfwpc`: the win not shown yet).
 */
class HacksawProtocol
{
    public function __construct(private readonly HacksawLibrary $library) {}

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function dispatch(GameContext $context, string $path, array $body, string $currency): array
    {
        return match ($path) {
            'play/authenticate' => $this->authenticate($context, $currency),
            'meta/gameInfo' => (array) ($this->config($context)['game_info'] ?? ['statusCode' => '0', 'statusMessage' => '', 'data' => null]),
            'play/bet' => isset($body['bets']) ? $this->bet($context, $body, $currency) : $this->next($context, $body, $currency),
            'play/balance' => $this->ack($context, $currency),
            default => $this->ack($context, $currency) + ['statusData' => null, 'dialog' => null, 'customData' => null],
        };
    }

    /** @return array<string, mixed> */
    private function authenticate(GameContext $context, string $currency): array
    {
        $cfg = $this->config($context);
        // a round left open (a reload) is over: its win was paid at its bet
        $g = (array) ($context->stateGet('hacksaw') ?? []);
        $context->statePut(['hacksaw' => ['seq' => (int) ($g['seq'] ?? random_int(1000, 9000)) + 1]]);
        $auth = (array) $cfg['auth'];
        $auth['roundId'] = null;
        $auth['roundStatus'] = null;
        $auth['gameState'] = null;
        $auth['events'] = null;
        $auth['pendingWin'] = '0';
        $auth['playerId'] = (string) Str::uuid();
        $auth['sessionUuid'] = (string) Str::uuid();
        $auth['freeRoundOffer'] = null;
        $auth['cheatsEnabled'] = false;

        return $auth + $this->ack($context, $currency);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function bet(GameContext $context, array $body, string $currency): array
    {
        $cfg = $this->config($context);
        $auth = (array) $cfg['auth'];
        $bet = (array) (((array) $body['bets'])[0] ?? []);
        $amount = (string) ($bet['betAmount'] ?? '');
        if (count((array) $body['bets']) !== 1 || ! in_array($amount, array_map('strval', (array) $auth['betLevels']), true)) {
            return self::error(9, 'Invalid bet');
        }
        $b = (int) $amount;
        $mode = (string) ($bet['buyBonus'] ?? '');
        $cost = 1;
        if ($mode !== '') {
            $offer = HacksawLiveClient::bonusGame($auth, $mode);
            if ($offer === null || ! in_array($mode, (array) ($cfg['modes_recorded'] ?? []), true)) {
                return self::error(9, 'This feature is not available');
            }
            $cost = (int) $offer['betCostMultiplier'];
        }
        $stake = round($b * $cost / 100, 2);
        if ($stake > $context->balance() + 1e-9) {
            return self::error(3, 'Insufficient funds');
        }
        $k = $b / max(1, (int) $cfg['bet']);   // recorded at the smallest bet level
        $context->placeBet($stake);
        $budget = min($context->bankAvailable(), $context->maxWin($stake));
        $round = $this->library->pick((string) $cfg['game_key'], $context->rtpTarget(), (int) floor($budget * 100 / $k + 1e-9), $mode);
        $win = (int) round($round->win * $k);
        $paid = $context->awardWin($win / 100);
        $context->recordRound(new SpinResult($stake, $paid, [], [], 'bet', ['hacksaw_round' => $round->id]),
            (string) json_encode(['round' => $round->id, 'bet' => $b, 'mode' => $mode]));
        $prev = (array) ($context->stateGet('hacksaw') ?? []);
        $g = ['round' => $round->id, 'next' => 1, 'k' => $k, 'final' => $this->cents($context), 'id' => (int) ($prev['seq'] ?? 1000) + 1];
        $g['seq'] = $g['id'];

        return $this->serve($context, $round, 0, $g, $currency);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function next(GameContext $context, array $body, string $currency): array
    {
        $g = $context->stateGet('hacksaw');
        $round = is_array($g) && isset($g['round']) ? HacksawRound::query()->find($g['round']) : null;
        $step = $round?->steps[(int) $g['next']] ?? null;
        $action = (string) ($body['continueInstructions']['action'] ?? '');
        if ($step === null || (string) ($body['roundId'] ?? '') !== (string) $g['id']) {
            // a round already completed (the client confirms it again after a reload): nothing left
            return ['round' => ['status' => 'completed', 'jackpotWin' => null, 'roundId' => (string) ($body['roundId'] ?? ''), 'possibleActions' => [], 'events' => []],
                'promotionNoLongerAvailable' => false, 'promotionWin' => null, 'offer' => null, 'freeRoundOffer' => null] + $this->ack($context, $currency);
        }
        if ($step['cmd'] !== $action) {
            // a choice the round offers (Le Pharaoh: free spins or lives) taken the other way
            // than recorded: go on with a round recorded down that branch
            $branch = $this->branch($context, $round, (int) $g['next'], $action, $g);
            if ($branch === null) {
                return self::error(9, 'Invalid action');
            }
            [$round, $g] = $branch;
        }
        $g['next'] = (int) $g['next'] + 1;

        return $this->serve($context, $round, (int) $g['next'] - 1, $g, $currency);
    }

    /**
     * The round to go on with when the player takes `$action` at the choice before
     * step `$i` of `$round` and the recording took another: a recorded round of the
     * game that reached the same choice (its offered actions, the pick event) and
     * took `$action` there, its remaining win nearest this one's so the draw's size
     * is kept. The difference is paid or taken back now and recorded as a round of
     * its own; the new round's later events get this round's win so far (`shift`).
     *
     * @param  array<string, mixed>  $g
     * @return array{0: HacksawRound, 1: array<string, mixed>}|null
     */
    private function branch(GameContext $context, HacksawRound $round, int $i, string $action, array $g): ?array
    {
        $at = self::choice($round, $i);
        if ($at === null || ! in_array($action, $at['actions'], true) || isset($g['shift'])) {
            return null;
        }
        $rest = $round->win - $at['awa'];
        $k = (float) $g['k'];
        $budget = (int) floor(min($context->bankAvailable(), 1e9) * 100 / $k + 1e-9);   // a demo's bank is endless
        $options = collect(Cache::remember('hacksaw:branch:'.$round->game_key.':'.md5($at['key'].$action), 3600,
            function () use ($round, $action, $at) {
                $found = [];
                $rows = HacksawRound::query()->where('game_key', $round->game_key)->where(fn ($q) => $q->where('steps', 'like', '%"cmd": "'.$action.'"%')->orWhere('steps', 'like', '%"cmd":"'.$action.'"%'))->select(['id', 'win', 'steps']);
                foreach ($rows->lazyById(100) as $r) {
                    foreach ($r->steps as $j => $s) {
                        $c = $j > 0 && $s['cmd'] === $action ? self::choice($r, $j) : null;
                        if ($c !== null && $c['key'] === $at['key']) {
                            $found[] = ['id' => $r->id, 'step' => $j, 'awa' => $c['awa'], 'rest' => $r->win - $c['awa']];
                        }
                    }
                }

                return $found;
            }));
        if ($options->isEmpty()) {
            return null;
        }
        $fits = $options->filter(fn (array $o) => $budget >= $o['rest'] - $rest);
        $pick = $fits->isNotEmpty()
            ? $fits->sortBy(fn (array $o) => abs($o['rest'] - $rest))->take(5)->random()
            : $options->sortBy('rest')->first();
        $alt = HacksawRound::query()->find($pick['id']);
        if ($alt === null) {
            return null;
        }
        $delta = (int) round(($pick['rest'] - $rest) * $k);
        if ($delta > 0) {
            $paid = $context->awardWin($delta / 100);
            $context->recordRound(new SpinResult(0.0, $paid, [], [], 'choice', ['hacksaw_round' => $alt->id]),
                (string) json_encode(['round' => $alt->id, 'from' => $round->id, 'action' => $action]));
            $delta = (int) round($paid * 100);
        } elseif ($delta < 0) {
            $context->clawback(-$delta / 100);
            $context->recordRound(new SpinResult(-$delta / 100, 0.0, [], [], 'choice', ['hacksaw_round' => $alt->id]),
                (string) json_encode(['round' => $alt->id, 'from' => $round->id, 'action' => $action]));
        }
        $g = ['round' => $alt->id, 'next' => $pick['step'], 'final' => (int) $g['final'] + $delta, 'shift' => $at['awa'] - $pick['awa']] + $g;

        return [$alt, $g];
    }

    /**
     * The choice `$round` offers before step `$i`: its actions, what it is (the
     * offered actions with the last event's name and contents) and the win so far.
     *
     * @return array{actions: list<string>, key: string, awa: int}|null
     */
    private static function choice(HacksawRound $round, int $i): ?array
    {
        $prev = (array) json_decode((string) ($round->steps[$i - 1]['reply'] ?? ''), true);
        $actions = array_values(array_filter((array) ($prev['round']['possibleActions'] ?? []), 'is_string'));
        $events = (array) ($prev['round']['events'] ?? []);
        if (count($actions) < 2 || $events === []) {
            return null;
        }
        $last = (array) end($events);
        sort($actions);

        return ['actions' => $actions, 'key' => json_encode([$actions, $last['etn'] ?? null, $last['c'] ?? null]), 'awa' => (int) ($last['awa'] ?? 0)];
    }

    /**
     * Step `$i`'s recorded reply at × k, with our round id and balance.
     *
     * @param  array<string, mixed>  $g
     * @return array<string, mixed>
     */
    private function serve(GameContext $context, HacksawRound $round, int $i, array $g, string $currency): array
    {
        $k = (float) $g['k'];
        $recorded = (array) json_decode((string) $round->steps[$i]['reply'], true);
        $last = (array) json_decode((string) $round->steps[count($round->steps) - 1]['reply'], true);
        $reply = $recorded;
        if (is_array($reply['round'] ?? null)) {
            $reply['round']['roundId'] = (string) $g['id'];
            $events = (array) ($reply['round']['events'] ?? []);
            if (! empty($g['shift'])) {   // a round gone on from another's choice: its win so far
                foreach ($events as $n => $e) {
                    if (is_array($e) && isset($e['awa'])) {
                        $awa = (int) $e['awa'] + (int) $g['shift'];
                        $events[$n]['awa'] = is_string($e['awa']) ? (string) $awa : $awa;
                    }
                }
            }
            $reply['round']['events'] = self::scaleEvents($events, $k, (array) ($this->config($context)['not_money'] ?? []));
        }
        $at = (int) ($recorded['accountBalance']['balance'] ?? 0);
        if ($i > 0) {   // never below the balance after the bet (Betboy's Le Pharaoh takes the bet again at its choice, back at the end)
            $at = max($at, (int) (json_decode((string) $round->steps[0]['reply'], true)['accountBalance']['balance'] ?? 0));
        }
        $unpaid = $at - (int) ($last['accountBalance']['balance'] ?? 0);
        if ($unpaid !== 0) {
            $unpaid -= (int) ($g['shift'] ?? 0);   // a round gone on from another's choice: that one's win so far is unpaid too
        }
        $balance = (int) $g['final'] + (int) round($unpaid * $k);
        $reply['accountBalance'] = ['currencyCode' => $currency, 'balance' => (string) $balance, 'realBalance' => null, 'bonusBalance' => null];
        $reply['serverTime'] = gmdate('Y-m-d\TH:i:s\Z');
        $done = ! isset($round->steps[$i + 1]);
        $context->statePut(['hacksaw' => $done ? ['seq' => $g['seq']] : $g]);

        return $reply;
    }

    /**
     * Whether `$key` holds money: wa / awa (an event's win, the round's so far) and
     * every …Amount / …amount (winAmount, baseWinAmount, …) — a bet level is too.
     */
    public static function isMoney(string $key): bool
    {
        return in_array($key, ['wa', 'awa'], true) || preg_match('/(?:^a|A)mount$|(?:^c|C)ash$/', $key) === 1;
    }

    /**
     * A reply's events at × `$k`: money amounts scaled, except an action's fields the
     * game names as not money (`<at>.<key>`, e.g. Evil Eyes' `win.winAmount`: the
     * win in hundredths of the bet — {@see notMoney}).
     *
     * @param  array<mixed>  $events
     * @param  list<string>  $notMoney
     * @return array<mixed>
     */
    public static function scaleEvents(array $events, float $k, array $notMoney = []): array
    {
        if ($k == 1.0) {
            return $events;
        }
        foreach ($events as $i => $e) {
            if (! is_array($e)) {
                continue;
            }
            $actions = is_array($e['c']['actions'] ?? null) ? $e['c']['actions'] : null;
            if ($actions !== null) {
                unset($e['c']['actions']);
            }
            $e = self::scale($e, $k);
            if ($actions !== null) {
                foreach ($actions as $j => $a) {
                    if (! is_array($a) || ! is_array($a['data'] ?? null)) {
                        continue;
                    }
                    $keep = [];
                    foreach ($a['data'] as $key => $v) {
                        if (in_array(($a['at'] ?? '').'.'.$key, $notMoney, true)) {
                            $keep[$key] = $v;
                        }
                    }
                    $actions[$j]['data'] = array_replace(self::scale($a['data'], $k), $keep);
                }
                $e['c']['actions'] = $actions;
            }
            $events[$i] = $e;
        }

        return $events;
    }

    /**
     * An outcome library's action fields named like money that are not: one that
     * ever exceeds its round's whole win (`awa`) — at the recorded (smallest) bet
     * a bet multiple in hundredths shows ×10 the money it stands for.
     *
     * @param  iterable<HacksawRound>  $rounds
     * @return list<string> `<at>.<key>`
     */
    public static function notMoney(iterable $rounds): array
    {
        $out = [];
        foreach ($rounds as $round) {
            $events = [];
            foreach ($round->steps as $s) {
                $events = [...$events, ...(array) (json_decode((string) $s['reply'], true)['round']['events'] ?? [])];
            }
            $final = max([0, ...array_map(fn ($e) => (int) ($e['awa'] ?? 0), $events)]);
            foreach ($events as $e) {
                foreach ((array) ($e['c']['actions'] ?? []) as $a) {
                    foreach ((array) ($a['data'] ?? []) as $key => $v) {
                        if (is_string($key) && self::isMoney($key) && is_numeric($v) && (int) $v > $final) {
                            $out[($a['at'] ?? '').'.'.$key] = true;
                        }
                    }
                }
            }
        }

        return array_keys($out);
    }

    /**
     * Money amounts × `$k`, at any depth — numbers or digit strings (kept a string).
     *
     * @param  array<mixed>  $node
     * @return array<mixed>
     */
    public static function scale(array $node, float $k): array
    {
        if ($k == 1.0) {
            return $node;
        }
        foreach ($node as $key => $v) {
            if (is_array($v)) {
                $node[$key] = is_string($key) && self::isMoney($key)
                    ? array_map(fn ($x) => is_array($x) ? self::scale($x, $k) : self::times($x, $k), $v)
                    : self::scale($v, $k);
            } elseif (is_string($key) && self::isMoney($key)) {
                $node[$key] = self::times($v, $k);
            }
        }

        return $node;
    }

    private static function times(mixed $v, float $k): mixed
    {
        if (is_int($v) || is_float($v)) {
            return (int) round($v * $k);
        }
        if (is_string($v) && preg_match('/^-?\d+$/', $v)) {
            return (string) (int) round((int) $v * $k);
        }

        return $v;
    }

    /** @return array<string, mixed> */
    private function ack(GameContext $context, string $currency): array
    {
        return ['statusCode' => 0, 'statusMessage' => '',
            'accountBalance' => ['currencyCode' => $currency, 'balance' => (string) $this->cents($context), 'realBalance' => null, 'bonusBalance' => null],
            'serverTime' => gmdate('Y-m-d\TH:i:s\Z')];
    }

    /** @return array<string, mixed> */
    private static function error(int $code, string $message): array
    {
        return ['statusCode' => $code, 'statusMessage' => $message];
    }

    private function cents(GameContext $context): int
    {
        return (int) round($context->balance() * 100);
    }

    /** @return array<string, mixed> */
    private function config(GameContext $context): array
    {
        return (array) ($context->config()->bonusConfig()['hacksaw'] ?? []);
    }
}
