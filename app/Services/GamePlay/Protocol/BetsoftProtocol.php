<?php

namespace App\Services\GamePlay\Protocol;

use App\Models\BetsoftRound;
use App\Services\GamePlay\Betsoft\BetsoftLibrary;
use App\Services\GamePlay\Betsoft\BetsoftLiveClient;
use App\Services\GamePlay\Engine\SlotEngine;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\SpinResult;
use Illuminate\Support\Facades\Cache;

/**
 * Betsoft's game server, for clients mirrored from Betboy: whole rounds recorded
 * on demo sessions at the smallest coin, served at the player's coin (see
 * {@see BetsoftLiveClient} for the wire). A reply is in coins; only BALANCE is
 * money: the balance after the bet, plus what the steps shown so far have won. The
 * whole win is paid when the round starts.
 *
 * All lines at one coin each, as recorded. Picks (holes to dig, icons to click)
 * show what the round holds next, wherever the player clicks; Miles Bellhouse's
 * choice of free spins and Book of Darkness' of a fighter are real ones: the round
 * goes on with free spins recorded that way ({@see branch}).
 *
 * Enchanted's golden keys stay from spin to spin until the third opens the door:
 * kept per coin, and each count has a library of its own (mode `keys:<n>`).
 */
class BetsoftProtocol
{
    /** Totals that run on over the round: a grafted step's go on from this round's own. */
    private const array RUNNING = ['COMPLEXWIN', 'BALANCE', 'TOTALPAYOUT'];

    public function __construct(private readonly BetsoftLibrary $library) {}

    /** @param array<string, string> $q the client's form */
    public function dispatch(GameContext $context, array $q): string
    {
        return match ($q['CMD'] ?? '') {
            'ENTER' => $this->enter($context),
            'PLACEBET' => $this->spin($context, (string) ($q['BET'] ?? '')),
            'DOBONUS' => $this->next($context, isset($q['CHOICE']) ? 'pick' : 'next', (int) ($q['CHOICE'] ?? 0)),
            'DOUBLEUP' => $this->doubleUp($context, (string) ($q['CHOICE'] ?? ''), (string) ($q['GAMBLE'] ?? '')),
            'FSTYPECHOICE' => $this->next($context, 'fs', (int) ($q['FSTYPE'] ?? -1)),
            // the time, the balance, the messages: nothing more to say
            default => $this->reply(['RESULT' => 'OK'], $context->balance()),
        };
    }

    private function enter(GameContext $context): string
    {
        // a round left open (a reload) is over: its win was paid when it started
        $s = ['play' => null, 'up' => null] + $this->state($context);
        $context->statePut(['betsoft' => $s]);
        $setup = (array) $this->config($context)['setup'];
        $coin = (int) ($s['coin'] ?? 0);
        $keys = (int) ($s['keys'][$coin] ?? 0);

        return $this->reply(['RESULT' => 'OK', 'BALANCE' => ''] + ['DEFCOIN' => (string) $coin] + $setup + ($keys > 0 ? ['KEYS' => (string) $keys] : []), $context->balance());
    }

    private function spin(GameContext $context, string $bet): string
    {
        $cfg = $this->config($context);
        $coins = self::coins((array) $cfg['setup']);
        if (! preg_match('#^(\d+)\|(\d+)\|(\d+)$#', $bet, $m) || ! isset($coins[(int) $m[1]]) || (int) $m[2] !== (int) $cfg['stake'] || (int) $m[3] !== 1) {
            return $this->error($context);
        }
        $coin = (int) $m[1];
        $value = $coins[$coin];   // cents
        $stake = $value * (int) $cfg['stake'] / 100;
        if ($stake > $context->balance() + 1e-9) {
            return $this->error($context);
        }
        $s = $this->state($context);
        $keys = (int) ($s['keys'][$coin] ?? 0);
        $context->placeBet($stake);
        $wallet = $context->balance();
        $budget = (int) floor(min($context->bankAvailable(), $context->maxWin($stake)) * 100 / $value + 1e-9);
        $round = $this->library->pick((string) $cfg['game_key'], $context->rtpTarget(), $budget, $keys > 0 ? "keys:{$keys}" : '');
        $paid = $context->awardWin($round->win * $value / 100);
        $context->recordRound(new SpinResult($stake, $paid, [], [], 'spin', ['betsoft_round' => $round->id]),
            (string) json_encode(['round' => $round->id, 'bet' => $bet]));
        unset($s['up']);
        $s = ['coin' => $coin, 'play' => ['value' => $value, 'stake' => $stake, 'wallet' => $wallet, 'round' => $round->id, 'step' => 0, 'shift' => 0, 'picked' => []]] + $s;

        return $this->show($context, $round, $s);
    }

    /** The round's next step. */
    private function next(GameContext $context, string $kind, int $option): string
    {
        $s = $this->state($context);
        $play = $s['play'] ?? null;
        $round = is_array($play) ? BetsoftRound::query()->find($play['round']) : null;
        $i = is_array($play) ? (int) $play['step'] + 1 : 0;
        if ($round === null || ! isset($round->steps[$i])) {
            return $this->error($context);
        }
        [$want, $options] = self::choices($round, $i - 1);
        if ($want === 'fs' && $kind === 'pick') {   // Book of Darkness' fighter comes as a pick
            $kind = 'fs';
        }
        if ($want !== $kind || ($want !== 'next' && (! in_array($option, $options, true) || in_array($option, $play['picked'], true)))) {
            return $this->error($context);
        }
        $s['play']['picked'] = $want === 'pick' ? [...$play['picked'], $option] : [];
        unset($s['play']['board']);
        if ($want === 'fs' && $round->steps[$i]['cmd'] !== "fs:{$option}") {
            $at = $this->branch($context, $round, $i, $option, $play);
            if ($at === null) {
                return $this->error($context);
            }
            // the reels stay as they were until the first free spin
            $s['play']['board'] = BetsoftLiveClient::parse($round->steps[$i - 1]['reply'])['STOPREEL'] ?? null;
            [$round, $i, $s['play']['shift']] = $at;
        }
        $s['play'] = ['round' => $round->id, 'step' => $i] + $s['play'];

        return $this->show($context, $round, $s);
    }

    /**
     * Free spins of the kind picked, out of all recorded — the game's own odds —
     * among those the bank can pay. The difference in win is paid or taken back
     * now, a round of its own.
     *
     * @param  array<string, mixed>  $play
     * @return array{0: BetsoftRound, 1: int, 2: int}|null the round, the step, and what its running totals are short of (coins)
     */
    private function branch(GameContext $context, BetsoftRound $round, int $i, int $option, array $play): ?array
    {
        $won = self::won($round, $i - 1);
        $rest = $round->win - $won;
        $value = (int) $play['value'];
        $budget = (int) floor(min($context->bankAvailable(), $context->maxWin((float) $play['stake'])) * 100 / $value + 1e-9);
        $found = collect(self::continuations($round->game_key))->where('option', $option);
        if ($found->isEmpty()) {
            return null;
        }
        $fits = $found->filter(fn (array $o) => $budget >= $o['rest'] - $rest);
        $pick = $fits->isNotEmpty() ? $fits->random() : $found->sortBy('rest')->first();
        $delta = ($pick['rest'] - $rest) * $value / 100;
        $paid = $delta > 0 ? $context->awardWin($delta) : 0.0;
        if ($delta < 0) {
            $context->clawback(-$delta);
        }
        if ($delta != 0) {
            $context->recordRound(new SpinResult(max(0.0, -$delta), $paid, [], [], 'choice', ['betsoft_round' => $pick['id']]),
                (string) json_encode(['round' => $pick['id'], 'from' => $round->id, 'option' => $option]));
        }

        return [BetsoftRound::query()->findOrFail($pick['id']), $pick['step'], (int) $play['shift'] + $won - $pick['before']];
    }

    /**
     * Every recorded choice of free spins of a game's library.
     *
     * @return list<array{id: int, step: int, option: int, before: int, rest: int}>
     */
    public static function continuations(string $game): array
    {
        return Cache::remember("betsoft:branches:{$game}", 3600, function () use ($game) {
            $found = [];
            foreach (BetsoftRound::query()->where('game_key', $game)->where('feature', true)->select(['id', 'win', 'steps'])->lazyById(100) as $r) {
                foreach ($r->steps as $j => $st) {
                    if ($j > 0 && str_starts_with((string) $st['cmd'], 'fs:')) {
                        $before = self::won($r, $j - 1);
                        $found[] = ['id' => $r->id, 'step' => $j, 'option' => (int) substr((string) $st['cmd'], strlen('fs:')), 'before' => $before, 'rest' => $r->win - $before];
                    }
                }
            }

            return $found;
        });
    }

    /**
     * What the round waits for at a step ({@see BetsoftLiveClient::choices}).
     *
     * @return array{0: 'fs'|'pick'|'next', 1: list<int>}
     */
    private static function choices(BetsoftRound $round, int $step): array
    {
        $icons = '';
        for ($i = $step; $i >= 0 && $icons === ''; $i--) {
            $icons = BetsoftLiveClient::parse($round->steps[$i]['reply'])['CLICKMEICONS'] ?? '';
        }

        return BetsoftLiveClient::choices(BetsoftLiveClient::parse($round->steps[$step]['reply']), $icons);
    }

    /** What a round has won by a step, coins. */
    private static function won(BetsoftRound $round, int $step): int
    {
        return (int) (BetsoftLiveClient::parse($round->steps[$step]['reply'])['BALANCE'] ?? 0);
    }

    /**
     * The step the play stands at.
     *
     * @param  array<string, mixed>  $s
     */
    private function show(GameContext $context, BetsoftRound $round, array $s): string
    {
        $play = $s['play'];
        $r = BetsoftLiveClient::parse($round->steps[(int) $play['step']]['reply']);
        foreach (self::RUNNING as $k) {
            if (isset($r[$k])) {
                $r[$k] = (string) ((int) $r[$k] + (int) $play['shift']);
            }
        }
        if (isset($r['STOPREEL'], $play['board'])) {
            $r['STOPREEL'] = $play['board'];
        }
        foreach (['CHOICEHISTORY', 'GHIST'] as $k) {   // Enchanted's icons, Gold Diggers' holes
            if (isset($r[$k])) {
                $r[$k] = self::history($round, $play, $r[$k]);
            }
        }
        if (isset($r['CLICKMEHISTORY'])) {
            $r['CLICKMEHISTORY'] = self::history($round, $play, $r['CLICKMEHISTORY'], true);
        }
        $balance = (float) $play['wallet'] + (int) $r['BALANCE'] * (int) $play['value'] / 100;
        if (! isset($round->steps[(int) $play['step'] + 1])) {
            $s['play'] = null;
            $s['keys'][(int) $s['coin']] = (int) ($r['KEYS'] ?? 0);
            $balance = $context->balance();
            // Magic Shoppe's double-up on what a spin won
            $up = isset($r['GAMBLE']) && $context->config()->hasGamble() ? (int) ($r['COMPLEXWIN'] ?? 0) : 0;
            unset($r['GAMBLE'], $r['DUPP']);
            if ($up > 0) {
                $s['up'] = ['coins' => $up, 'value' => (int) $play['value']];
                $r += ['GAMBLE' => 'ALL', 'DUPP' => self::stakes($up)];
            }
        }
        $context->statePut(['betsoft' => $s]);

        return $this->reply(['RESULT' => 'OK'] + $r, $balance);
    }

    /**
     * Heads or tails for the win, or half of it: twice the stake or nothing, and
     * again with what is left. Played by us ({@see SlotEngine::gamble}).
     */
    private function doubleUp(GameContext $context, string $choice, string $how): string
    {
        $s = $this->state($context);
        $up = $s['up'] ?? null;
        if (! is_array($up) || ! in_array($choice, ['HEADS', 'TAILS'], true) || ! in_array($how, ['ALL', 'HALF'], true)) {
            return $this->error($context);
        }
        $stake = $how === 'ALL' ? (int) $up['coins'] : intdiv((int) $up['coins'], 2);
        $amount = $stake * (int) $up['value'] / 100;
        if ($stake < 1 || $amount > $context->balance() + 1e-9) {   // the win was spent elsewhere meanwhile
            return $this->error($context);
        }
        $won = app(SlotEngine::class)->gamble($context, $amount)['won'];
        $won ? $context->awardWin($amount) : $context->clawback($amount);
        $context->recordRound(new SpinResult($won ? 0.0 : $amount, $won ? $amount * 2 : 0.0, [], [], 'gamble'),
            (string) json_encode(['gamble' => $won ? 'won' : 'lost', 'amount' => $amount]));
        $left = (int) $up['coins'] + ($won ? $stake : -$stake);
        $s['up'] = $left > 0 ? ['coins' => $left] + $up : null;
        $context->statePut(['betsoft' => $s]);

        return $this->reply(['RESULT' => 'OK', 'COIN' => $won ? $choice : ($choice === 'HEADS' ? 'TAILS' : 'HEADS'), 'DUWIN' => $won ? 'TRUE' : 'FALSE',
            'GAMBLE' => $how, 'STATE' => 'MAIN', 'DUPP' => self::stakes($left)], $context->balance());
    }

    /** What may be staked, all or half, and what each would pay, coins. */
    private static function stakes(int $coins): string
    {
        $half = intdiv($coins, 2);

        return "{$coins},{$half}|".($coins * 2).','.($half * 2);
    }

    /**
     * Enchanted's clicked icons, Gold Diggers' dug holes: what was found in the recorded order, at the
     * places the player clicked.
     *
     * @param  array<string, mixed>  $play
     * @param  bool  $named  each find comes with its place (`place,pay`), as the gopher's icons do
     */
    private static function history(BetsoftRound $round, array $play, string $recorded, bool $named = false): string
    {
        $values = explode('|', $recorded);
        if ($play['picked'] === []) {
            return $recorded;
        }
        $steps = $round->steps;
        $order = [];
        for ($i = (int) $play['step']; $i > 0 && str_starts_with((string) $steps[$i]['cmd'], 'pick:'); $i--) {
            array_unshift($order, (int) substr((string) $steps[$i]['cmd'], strlen('pick:')));
        }
        if ($named) {
            $place = array_combine($order, array_slice($play['picked'], 0, count($order)));

            return (string) preg_replace_callback('#(\d+),#', fn (array $m) => ($place[(int) $m[1]] ?? $m[1]).',', $recorded);
        }
        $at = self::choices($round, $i)[1];   // the clickable places
        $shown = array_fill(0, count($values), '-1');
        foreach ($order as $n => $place) {
            $shown[(int) array_search($play['picked'][$n] ?? $place, $at, true)] = $values[(int) array_search($place, $at, true)];
        }

        return implode('|', $shown);
    }

    /** @param array<string, string> $setup @return list<int> the coins, cents */
    public static function coins(array $setup): array
    {
        return array_map(fn (string $c) => (int) round((float) $c * 100), explode(' ', trim((string) $setup['IBETVALUES'])));
    }

    private function error(GameContext $context): string
    {
        return $this->reply(['RESULT' => 'REQUEST_ERROR', 'ERRORCATEGORY' => 'FATAL', 'ERRORTEXT' => 'REQUEST_ERROR'], $context->balance());
    }

    /** @param array<string, string> $r */
    private function reply(array $r, float $balance): string
    {
        return BetsoftLiveClient::join(['BALANCE' => (string) round($balance, 2)] + $r + ['BONUSBALANCE' => '0', 'TIME' => (string) (int) (microtime(true) * 1000), 'END' => '0']);
    }

    /** @return array<string, mixed> */
    private function state(GameContext $context): array
    {
        return (array) ($context->stateGet('betsoft') ?? []);
    }

    /** @return array<string, mixed> */
    private function config(GameContext $context): array
    {
        return (array) ($context->config()->bonusConfig()['betsoft'] ?? []);
    }
}
