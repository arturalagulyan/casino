<?php

namespace App\Services\GamePlay\Protocol;

use App\Models\RelaxRound;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Relax\RelaxLibrary;
use App\Services\GamePlay\Relax\RelaxLiveClient;
use App\Services\GamePlay\SpinResult;
use Illuminate\Support\Facades\Cache;

/**
 * Relax Gaming's game server, our side — what the client POSTs to its server
 * URL (/relax/{session}/engine?/<action>):
 *
 *   gettoken, rmlogin          the session: the recorded setup (bet sizes, paylines,
 *                              buyFeatureCost…), our balance, a finished last round
 *   play {ga: spin, ba[, buyFeature, mode]}   stake taken (ba cents: the bet, × the
 *                              feature's price when bought), a round drawn from the
 *                              outcome library ({@see RelaxLibrary}), its whole win paid,
 *                              its first recorded reply served
 *   play {ga: pick, pick} / {ga: play|gamble}   the round's next recorded reply — when
 *                              the player chose otherwise than the recording, the
 *                              continuation of a round recorded down that branch
 *                              ({@see branch})
 *   gamefinished, ping, setrealitychecklimits…  acks
 *
 * Money: cents. Rounds are recorded at the smallest bet; served at bet b every
 * money field (the game's list, bonus_config relax.money: {@see classify}) is
 * × b / recorded. A reply's balance (stats.b) is ours, as far before the
 * round's end as the recording's was.
 */
class RelaxProtocol
{
    /** Money fields of every game. */
    private const array MONEY = ['win', 'ba', 'correspondingBa'];

    public function __construct(private readonly RelaxLibrary $library) {}

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function dispatch(GameContext $context, string $action, array $body, string $currency): array
    {
        return match ($action) {
            'gettoken' => ['response' => ['remoteusername' => '', 'replaytoken' => 'replaytoken', 'servertime' => time(), 'token' => 'token', 'userid' => 'userid'], 'status' => 'ok'],
            'rmlogin', 'funmoneylogin', 'demormlogin' => $this->login($context, $currency),
            'play' => ($body['ga'] ?? '') === 'spin' ? $this->spin($context, $body, $currency) : $this->next($context, $body, $currency),
            'ping' => $this->stats($context, $currency),
            'gamefinished' => ['updated' => 'true'],
            default => ['status' => 'ok'],
        };
    }

    /** @return array<string, mixed> */
    private function login(GameContext $context, string $currency): array
    {
        $cfg = $this->config($context);
        // a round left open (a reload) is over: its win was paid at its bet
        $context->statePut(['relax' => null]);
        $login = (array) $cfg['login'];
        $login['stats'] = $this->stats($context, $currency) + ['realityCheck' => ['result' => 0, 'sessionMinutes' => 0, 'lossLimit' => null, 'winSum' => 0,
            'resetedResult' => 0, 'hardErrors' => false, 'totalSessionMinutes' => 0, 'sessionLimitSeconds' => null, 'betSum' => 0, 'status' => 'ok']];
        $login['sid'] = sha1((string) $context->session()->token);

        return $login;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function spin(GameContext $context, array $body, string $currency): array
    {
        $cfg = $this->config($context);
        $login = (array) $cfg['login'];
        $ba = (int) ($body['ba'] ?? 0);
        $mode = '';
        $price = 1;
        if (! empty($body['buyFeature'])) {
            $modes = RelaxLiveClient::buyModes($login);
            $mode = count($modes) === 1 && isset($modes['buy']) ? 'buy' : RelaxLiveClient::modeName($body[$cfg['mode_field'] ?? 'buyFeatureMode'] ?? '');
            if (! isset($modes[$mode]) || ! in_array($mode, (array) ($cfg['modes_recorded'] ?? []), true)) {
                return self::error('This feature is not available');
            }
            $price = $modes[$mode];
        }
        $bet = intdiv($ba, max(1, $price));
        if ($bet * $price !== $ba || ! in_array($bet, array_map('intval', (array) $login['limits']['legalBets']), true)) {
            return self::error('Invalid bet');
        }
        $stake = $ba / 100;
        if ($stake > $context->balance() + 1e-9) {
            return ['stats' => $this->stats($context, $currency)] + self::error('Not enough funds for chosen betsize', 506);
        }
        $k = $bet / max(1, (int) $cfg['bet']);   // recorded at the smallest bet
        $context->placeBet($stake);
        $budget = min($context->bankAvailable(), $context->maxWin($stake));
        $round = $this->library->pick((string) $cfg['game_key'], $context->rtpTarget(), (int) floor($budget * 100 / $k + 1e-9), $mode);
        $paid = $context->awardWin((int) round($round->win * $k) / 100);
        $context->recordRound(new SpinResult($stake, $paid, [], [], $mode === '' ? 'spin' : 'buy', ['relax_round' => $round->id]),
            (string) json_encode(['round' => $round->id, 'bet' => $bet, 'mode' => $mode]));

        return $this->serve($context, $round, 0, ['round' => $round->id, 'next' => 1, 'k' => $k, 'final' => $this->cents($context)], $currency);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function next(GameContext $context, array $body, string $currency): array
    {
        $g = $context->stateGet('relax');
        $round = is_array($g) && isset($g['round']) ? RelaxRound::query()->find($g['round']) : null;
        $step = $round?->steps[(int) $g['next']] ?? null;
        if ($step === null) {
            return self::error('No round in progress');
        }
        $cmd = (string) ($body['ga'] ?? '').(($body['ga'] ?? '') === 'pick' ? ':'.(int) ($body['pick'] ?? 0) : '');
        if ($step['cmd'] !== $cmd) {
            // a choice taken the other way than recorded: go on with a round recorded down that branch
            $branch = $this->branch($context, $round, (int) $g['next'], $cmd, $g);
            if ($branch === null) {
                return self::error('Invalid pick');
            }
            [$round, $g] = $branch;
        }
        $g['next'] = (int) $g['next'] + 1;

        return $this->serve($context, $round, (int) $g['next'] - 1, $g, $currency);
    }

    /**
     * The round to go on with when the player takes `$cmd` at the choice before
     * step `$i` of `$round` and the recording took another: a recorded round of
     * the game that reached the same choice ({@see choiceKey}) and took `$cmd`
     * there, drawn at random (the game's own odds down that branch) among those
     * the bank can pay.
     * Its replies from there are served grafted onto this round's base spin
     * ({@see graft}); the difference in win is paid or taken back now, recorded
     * as a round of its own.
     *
     * @param  array<string, mixed>  $g
     * @return array{0: RelaxRound, 1: array<string, mixed>}|null
     */
    private function branch(GameContext $context, RelaxRound $round, int $i, string $cmd, array $g): ?array
    {
        $before = (array) json_decode((string) $round->steps[$i - 1]['reply'], true);
        $options = RelaxLiveClient::choices((string) ($this->config($context)['game_id'] ?? ''), $before);
        if (! in_array($cmd, $options, true) || isset($g['graft'])) {
            return null;
        }
        $key = self::choiceKey($before);
        $rest = $round->win - self::baseWin($before);
        $k = (float) $g['k'];
        $budget = (int) floor(min($context->bankAvailable(), 1e9) * 100 / $k + 1e-9);   // a demo's bank is endless
        // the continuations down `$cmd`: from the same choice in the same mode, else from
        // any choice offering it (a rarer trigger, e.g. 4 scatters), else in any mode
        $all = collect(self::continuations($round->game_key))->where('cmd', $cmd);
        $found = $all->where('mode', $round->mode)->where('key', $key);
        if ($found->isEmpty()) {
            $found = $all->where('mode', $round->mode);
        }
        if ($found->isEmpty()) {
            $found = $all->where('key', $key)->isNotEmpty() ? $all->where('key', $key) : $all;
        }
        if ($found->isEmpty()) {
            return null;
        }
        // drawn as the game would draw it (its own odds down that branch), within the bank
        $fits = $found->filter(fn (array $o) => $budget >= $o['rest'] - $rest);
        $pick = $fits->isNotEmpty() ? $fits->random() : $found->sortBy('rest')->first();
        $alt = RelaxRound::query()->find($pick['id']);
        if ($alt === null) {
            return null;
        }
        $delta = (int) round(($pick['rest'] - $rest) * $k);
        if ($delta > 0) {
            $paid = $context->awardWin($delta / 100);
            $context->recordRound(new SpinResult(0.0, $paid, [], [], 'choice', ['relax_round' => $alt->id]),
                (string) json_encode(['round' => $alt->id, 'from' => $round->id, 'pick' => $cmd]));
            $delta = (int) round($paid * 100);
        } elseif ($delta < 0) {
            $context->clawback(-$delta / 100);
            $context->recordRound(new SpinResult(-$delta / 100, 0.0, [], [], 'choice', ['relax_round' => $alt->id]),
                (string) json_encode(['round' => $alt->id, 'from' => $round->id, 'pick' => $cmd]));
        }

        return [$alt, ['round' => $alt->id, 'next' => $pick['step'], 'final' => (int) $g['final'] + $delta,
            'graft' => ['from' => $round->id, 'step' => $i - 1, 'alt' => $pick['step'] - 1]] + $g];
    }

    /**
     * Every recorded continuation after a choice of a game's library: the round,
     * the step taken, what was taken and at what choice, the win after it.
     *
     * @return list<array{id: int, mode: string, step: int, cmd: string, key: string, rest: int}>
     */
    public static function continuations(string $game): array
    {
        return Cache::remember("relax:branches:{$game}", 3600, function () use ($game) {
            $found = [];
            $rows = RelaxRound::query()->where('game_key', $game)->where('mode', 'not like', '~%')
                ->where(fn ($q) => $q->where('steps', 'like', '%"cmd": "pick:%')->orWhere('steps', 'like', '%"cmd":"pick:%')
                    ->orWhere('steps', 'like', '%"cmd": "play"%')->orWhere('steps', 'like', '%"cmd":"play"%')
                    ->orWhere('steps', 'like', '%"cmd": "gamble"%')->orWhere('steps', 'like', '%"cmd":"gamble"%'))
                ->select(['id', 'mode', 'win', 'steps']);
            foreach ($rows->lazyById(100) as $r) {
                foreach ($r->steps as $j => $st) {
                    if ($j > 0) {
                        $prev = (array) json_decode((string) $r->steps[$j - 1]['reply'], true);
                        $found[] = ['id' => $r->id, 'mode' => $r->mode, 'step' => $j, 'cmd' => (string) $st['cmd'], 'key' => self::choiceKey($prev), 'rest' => $r->win - self::baseWin($prev)];
                    }
                }
            }

            return $found;
        });
    }

    /**
     * What a choice is, from the reply that offers it: its plain fields (the
     * feature, the picks offered, the wheel's prize, the scatters that triggered
     * it…) — not the spin's own (symbols, stops, wins).
     *
     * @param  array<string, mixed>  $reply
     */
    public static function choiceKey(array $reply): string
    {
        $key = [];
        foreach ($reply as $k => $v) {
            if (in_array($k, ['win', 'roundId', 'stats', 'ended', 'stops', 'symbols', 'ba', 'correspondingBa', 'timestamp', 'winnings'], true)) {
                continue;
            }
            if (is_scalar($v) || $v === null || (is_array($v) && array_is_list($v) && array_filter($v, fn ($x) => ! is_scalar($x)) === [])) {
                $key[$k] = $v;
            }
        }
        $gens = (array) ($reply['generations'] ?? []);
        if ($gens !== [] && is_array(end($gens)) && isset(end($gens)['scatterCount'])) {
            $key['scatterCount'] = end($gens)['scatterCount'];
        }
        ksort($key);

        return (string) json_encode($key);
    }

    /** The win a reply waiting for a choice has shown so far (Beast Mode: its cascades' running total). @param array<string, mixed> $reply */
    public static function baseWin(array $reply): int
    {
        $win = (int) ($reply['win'] ?? 0);
        $gens = (array) ($reply['generations'] ?? []);
        if ($win === 0 && $gens !== [] && is_array(end($gens))) {
            $win = (int) (end($gens)['runningTotal'] ?? 0);
        }

        return $win;
    }

    /**
     * An alternative round's reply after the choice, on this round's base spin:
     * the fields the choice leaves alone in the alternative's recording (the base
     * spin's symbols, stops, wins…) taken from this round's reply before the
     * choice, the win shifted by the two base spins' difference.
     *
     * @param  array<string, mixed>  $reply  the alternative's reply
     * @param  array<string, mixed>  $altBefore  the alternative's reply before its choice
     * @param  array<string, mixed>  $ownBefore  this round's reply before the choice
     * @return array<string, mixed>
     */
    public static function graft(array $reply, array $altBefore, array $ownBefore): array
    {
        foreach ($ownBefore as $k => $v) {
            if (in_array($k, ['stats', 'ended', 'win'], true)) {
                continue;
            }
            if (array_key_exists($k, $altBefore) && array_key_exists($k, $reply) && $altBefore[$k] === $reply[$k]) {
                $reply[$k] = $v;
            }
        }
        if (isset($reply['win'])) {
            $reply['win'] = (int) $reply['win'] - self::baseWin($altBefore) + self::baseWin($ownBefore);
        }

        return $reply;
    }

    /**
     * Step `$i`'s recorded reply at × k, with our balance.
     *
     * @param  array<string, mixed>  $g
     * @return array<string, mixed>
     */
    private function serve(GameContext $context, RelaxRound $round, int $i, array $g, string $currency): array
    {
        $cfg = $this->config($context);
        $k = (float) $g['k'];
        $reply = (array) json_decode((string) $round->steps[$i]['reply'], true);
        $last = (array) json_decode((string) $round->steps[count($round->steps) - 1]['reply'], true);
        $at = (int) ($reply['stats']['b'] ?? 0);
        $unpaid = $at - (int) ($last['stats']['b'] ?? 0);
        if (isset($g['graft'])) {
            $own = RelaxRound::query()->find($g['graft']['from']);
            $ownBefore = (array) json_decode((string) ($own?->steps[$g['graft']['step']]['reply'] ?? '[]'), true);
            $altBefore = (array) json_decode((string) $round->steps[$g['graft']['alt']]['reply'], true);
            $reply = self::graft($reply, $altBefore, $ownBefore);
        }
        $reply = self::scale($reply, $k, [...self::MONEY, ...(array) ($cfg['money'] ?? [])]);
        $reply['stats'] = ['b' => (int) $g['final'] + (int) round($unpaid * $k)] + (array) ($reply['stats'] ?? []);
        $reply['stats']['currency'] = $currency;
        $done = ! isset($round->steps[$i + 1]);
        $context->statePut(['relax' => $done ? null : $g]);

        return $reply;
    }

    /**
     * A reply's money fields × `$k`: those whose path (keys joined by dots, a list's
     * items as [] — a mixed list's, a tuple's, as [i]) is in `$money`.
     *
     * @param  array<mixed>  $node
     * @param  list<string>  $money
     * @return array<mixed>
     */
    public static function scale(array $node, float $k, array $money, string $path = ''): array
    {
        if ($k == 1.0) {
            return $node;
        }
        $set = array_flip($money);
        $walk = function (array $node, string $path) use (&$walk, $set, $k): array {
            $tuple = array_is_list($node) && self::isTuple($node);
            foreach ($node as $key => $v) {
                $p = array_is_list($node) ? $path.($tuple ? self::place($node, $key) : '[]') : ($path === '' ? (string) $key : "{$path}.{$key}");
                if (is_array($v)) {
                    $node[$key] = $walk($v, $p);
                } elseif ((is_int($v) || is_float($v)) && isset($set[$p])) {
                    $node[$key] = is_int($v) ? (int) round($v * $k) : round($v * $k, 2);
                }
            }

            return $node;
        };

        return $walk($node, $path);
    }

    /**
     * Tuples of these kinds hold counts where a win tuple holds its amount
     * (Wild Chapo: ["normal", 13, 20, …] beside ["freespins", 0, 7, …]).
     */
    private const array COUNT_KINDS = ['freespins', 'symbol', 'bonus'];

    /** An item's place in a tuple, by its kind when the tuple is one of {@see COUNT_KINDS}: `[2]`, `[freespins:2]`. @param list<mixed> $tuple */
    private static function place(array $tuple, int|string $key): string
    {
        return is_string($tuple[0] ?? null) && in_array($tuple[0], self::COUNT_KINDS, true) ? "[{$tuple[0]}:{$key}]" : "[{$key}]";
    }

    /** A list whose items are of mixed kinds (["normal", 21, 2, [...], "L7", 1]): its items are told apart by place. @param list<mixed> $list */
    public static function isTuple(array $list): bool
    {
        $kinds = [];
        foreach ($list as $v) {
            $kinds[is_array($v) ? 'a' : (is_string($v) ? 's' : (is_bool($v) || $v === null ? 'b' : 'n'))] = true;
        }

        return count($kinds) > 1;
    }

    /**
     * Every number's path in a reply, with its value (see {@see scale}).
     *
     * @param  array<mixed>  $node
     * @param  array<string, list<int|float>>  $out
     */
    public static function numbers(array $node, array &$out, string $path = ''): void
    {
        $tuple = array_is_list($node) && self::isTuple($node);
        foreach ($node as $key => $v) {
            $p = array_is_list($node) ? $path.($tuple ? self::place($node, $key) : '[]') : ($path === '' ? (string) $key : "{$path}.{$key}");
            if (is_array($v)) {
                self::numbers($v, $out, $p);
            } elseif (is_int($v) || is_float($v)) {
                $out[$p][] = $v;
            }
        }
    }

    /**
     * The money fields of a game's replies, told from the rest by rounds recorded
     * at `$factor` × the smallest bet (`$high`) beside the library's (`$low`): a
     * field is money when, at the higher bet, every value is a multiple of the
     * factor and the values grow with it (a count or a multiplier does not).
     *
     * @param  iterable<RelaxRound>  $low
     * @param  iterable<RelaxRound>  $high
     * @return array{money: list<string>, doubtful: array<string, string>}
     */
    public static function classify(iterable $low, iterable $high, int $factor): array
    {
        $collect = function (iterable $rounds): array {
            $out = [];
            foreach ($rounds as $r) {
                foreach ($r->steps as $s) {
                    $reply = (array) json_decode((string) $s['reply'], true);
                    unset($reply['stats']);
                    self::numbers($reply, $out);
                }
            }

            return $out;
        };
        $lo = $collect($low);
        $hi = $collect($high);
        $money = [];
        $doubtful = [];
        foreach (array_unique([...array_keys($lo), ...array_keys($hi)]) as $p) {
            if (in_array($p, self::MONEY, true) || preg_match('#(^|\.)(stops|x|y|position|positions|roundId|timestamp|spinsLeft|spinsPlayed)(\[\]|$)#i', $p)) {
                continue;
            }
            $h = array_values(array_filter($hi[$p] ?? [], fn ($v) => $v != 0));
            $l = array_values(array_filter($lo[$p] ?? [], fn ($v) => $v != 0));
            if ($h === [] && $l === []) {
                // never other than 0 in the samples: by its name (respins[].runningTotal)
                if (preg_match('#(win|total|amount|payout|cash|prize)(\[\])*$#i', $p)) {
                    $money[] = $p;
                }

                continue;
            }
            $multiples = $h !== [] && array_filter($h, fn ($v) => fmod((float) $v, $factor) != 0.0) === [];
            $ratio = ($h !== [] && $l !== []) ? (array_sum($h) / count($h)) / max(1e-9, array_sum($l) / count($l)) : null;
            $note = sprintf('hi %d values%s, lo %d, ratio %s', count($h), $multiples ? ' all ×'.$factor : '', count($l), $ratio === null ? '-' : round($ratio, 1));
            // (a thin high-bet sample — a rare feature's — can miss the ratio: ten multiples
            // there, where the smallest bet's values are not all multiples, are as telling)
            $loMultiples = $l !== [] && array_filter($l, fn ($v) => fmod((float) $v, $factor) != 0.0) === [];
            if ($multiples && count($h) >= 3 && ($ratio === null || $ratio > $factor / 2 || (count($h) >= 10 && ! $loMultiples))) {
                $money[] = $p;
                if (count($h) < 10 || $ratio === null || $ratio > $factor * 4) {
                    $doubtful[$p] = 'money? '.$note;
                }
            } elseif ($h === [] || count($h) < 3 || ($multiples && $ratio !== null)) {
                $doubtful[$p] = 'not money? '.$note;
            }
        }
        sort($money);

        return ['money' => $money, 'doubtful' => $doubtful];
    }

    /** @return array<string, mixed> */
    private function stats(GameContext $context, string $currency): array
    {
        return ['b' => $this->cents($context), 'fm' => 100000, 'currency' => $currency, 'tokens' => 0];
    }

    /** As Betboy's emulator answers a refused play ("Not enough funds for chosen betsize": 506). @return array<string, mixed> */
    private static function error(string $message, int $code = 500): array
    {
        return ['errorMessage' => $message, 'errorCode' => $code, 'status' => 'error'];
    }

    private function cents(GameContext $context): int
    {
        return (int) round($context->balance() * 100);
    }

    /** @return array<string, mixed> */
    private function config(GameContext $context): array
    {
        return (array) ($context->config()->bonusConfig()['relax'] ?? []);
    }
}
