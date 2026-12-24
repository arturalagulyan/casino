<?php

namespace App\Services\GamePlay\Protocol;

use App\Models\PushGamingRound;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\PushGaming\MuseumGamble;
use App\Services\GamePlay\PushGaming\PushGamingLibrary;
use App\Services\GamePlay\PushGaming\PushGamingLiveClient;
use App\Services\GamePlay\SpinResult;
use Illuminate\Support\Facades\Cache;

/**
 * Push Gaming's game server, for clients mirrored from Betboy: whole rounds
 * recorded on demo sessions at the smallest bet, served × the player's bet
 * ({@see PushGamingLiveClient} for the wire).
 *
 * A round's win is paid when it starts; until it is over the replies show the
 * balance after the bet, as the emulator does, and the client adds the win. A
 * play is kept as the list of recorded actions it showed, since every reply
 * lists them all.
 *
 * Choices: Dinopolis' cards are dealt face down, so the recorded cards are laid
 * out for the one the player turns to be the one recorded ({@see lay}); Big
 * Bamboo's gamble is a real branch — taken the other way than recorded, the round
 * goes on with one recorded that way ({@see branch}). Mystery Museum's gamble is
 * ours ({@see MuseumGamble}).
 *
 * What a player carries from spin to spin is theirs, not the recording's:
 * Jammin' Jars 2's gold vinyls ({@see jar}), Mad Cars' cars on the reels (a
 * recorded chain of spins, played on at the bet it was begun at).
 */
class PushGamingProtocol
{
    /** Money fields by name, whatever else a game's calibration finds (`money`, paths). */
    private const array MONEY = ['win', 'cumulativeWin', 'totalWin', 'totalBet', 'bet', 'moneyWon', 'baseWin', 'finalWin', 'winMoney', 'featureCost',
        'creditAmount', 'lineTotalWinMoney', 'mysteryWinMoneyBase', 'mysteryWinMoneyFreeSpins', 'totalInstantWins', 'totalClusterWins',
        'currentWin', 'nextWin', 'instantWinAmount', 'featureWinAmount', 'leftover', 'gambleTotalBet'];

    /** Gold vinyls a level of Jammin' Jars 2's Giga Jar takes; the library mode of rounds that fill it. */
    public const string JAR_MODE = '~jar';

    public function __construct(private readonly PushGamingLibrary $library, private readonly MuseumGamble $museum) {}

    /**
     * @param  array<string, mixed>  $body
     * @return array{0: array<mixed>|null, 1: int} the reply (null: empty) and its HTTP status
     */
    public function dispatch(GameContext $context, string $method, string $path, array $body): array
    {
        $setup = (array) ($this->config($context)['setup'] ?? []);

        return match (true) {
            $path === '/config' => [(array) $setup['config'], 200],
            $path === '/sessions' => [$this->session($context, (array) $setup['session']), 200],
            $path === '/settings' => [$this->settings($context), 200],
            $path === '/client-states' && $method === 'GET' => [['message' => 'Client state cannot be found.', 'occurrenceId' => sha1((string) $context->session()->token),
                'details' => ['code' => ['no_client_state']]], 200],
            $path === '/client-states' => [null, 200],
            // Big Bam Book's best plays of the player: kept by the client while it is open, or it does not start
            $path === '/player-leaderboard' && $method === 'GET' => [['message' => 'Player leaderboard cannot be found.', 'details' => ['code' => ['no_player_lb']]], 200],
            $path === '/player-leaderboard' => [null, 200],
            $path === '/wallet' => [$this->balance($context), 200],   // polled while idle
            $path === '/plays/last' => [['plays' => []], 200],
            $path === '/plays/latest', $path === '/actions/latest' => [$this->latest($context), 200],
            $method === 'PUT' && preg_match('#^/(actions|actions-v2|plays)/\d+$#', $path) === 1 => [$this->acknowledge($context), 200],
            $method === 'POST' && $path === '/actions-v2/buy-feature' => $this->answer($this->spin($context, $this->feature($context, (string) ($body['featureId'] ?? '-')), $body)),
            $method === 'POST' && in_array($path, ['/actions', '/actions-v2', '/plays'], true) => $this->answer($this->act($context, $body)),
            default => [['message' => 'Not found', 'details' => ['code' => ['not_found']]], 404],
        };
    }

    /** @param array<mixed> $reply @return array{0: array<mixed>, 1: int} */
    private function answer(array $reply): array
    {
        return [$reply, isset($reply['actions']) ? 200 : 400];
    }

    /** @param array<string, mixed> $body @return array<mixed> */
    private function act(GameContext $context, array $body): array
    {
        $action = (string) ($body['action'] ?? '');

        return match (true) {
            $action === 'spin', $action === 'mm-spin' => $this->spin($context, '', $body),
            $action === 'buy-feature' => $this->spin($context, 'buy', $body),
            $action === 'choice' => $this->choose($context, (int) ($body['option'] ?? 0)),
            in_array($action, ['mm-money-gamble-choice', 'mm-bonus-game-choice'], true) => $this->gamble($context, $action, $body),
            default => self::error('Invalid action'),
        };
    }

    /** A bought feature's mode: by name, or `buy` of the games with only one. */
    private function feature(GameContext $context, string $id): string
    {
        $modes = (array) ($this->config($context)['modes'] ?? []);

        return $id === 'free-spins' && ! isset($modes[$id]) && isset($modes['buy']) ? 'buy' : $id;
    }

    /** The wallet; amid a round without what it is going to win. @return array{balance: int, funds: list<array{type: string, balance: int}>} */
    private function balance(GameContext $context): array
    {
        $s = $this->state($context);
        $actions = empty($s['play']) ? [] : $this->show($context, $s)['actions'];
        $open = $actions !== [] && ! end($actions)['endOfPlay'];
        $balance = $open ? (int) $s['play']['wallet'] : self::cents($context);

        return ['balance' => $balance, 'funds' => [['type' => 'CASH', 'balance' => $balance]]];
    }

    /** @param array<string, mixed> $session @return array<string, mixed> */
    private function session(GameContext $context, array $session): array
    {
        // a round left open (a reload) is over: its win was paid at its bet
        $context->statePut(['push' => ['play' => null] + $this->state($context)]);

        return ['wallet' => $this->balance($context),
            'sessionId' => sha1((string) $context->session()->token)] + $session;
    }

    /** @return array<string, mixed> */
    private function settings(GameContext $context): array
    {
        $cfg = $this->config($context);
        $settings = (array) $cfg['setup']['settings'];
        $recorded = (array) ($cfg['modes_recorded'] ?? []);
        if (isset($settings['availableFeatures'])) {
            $settings['availableFeatures'] = array_values(array_filter((array) $settings['availableFeatures'], fn ($f) => in_array($f['featureId'], $recorded, true)));
        }

        return $settings;
    }

    /** The round a client opens on: the recorded fresh session's, with what the player carries. @return array<string, mixed> */
    private function latest(GameContext $context): array
    {
        $latest = (array) $this->config($context)['setup']['latest'];
        $s = $this->state($context);
        $n = count($latest['actions']) - 1;
        $latest['actions'][$n] = self::wallet($this->carried((array) $latest['actions'][$n], $s), self::cents($context));

        return $latest;
    }

    /** The client is through with a round: it again, complete, and the balance with its win. @return array<mixed> */
    private function acknowledge(GameContext $context): array
    {
        $s = $this->state($context);
        if (empty($s['play'])) {
            return $this->latest($context);
        }
        $reply = $this->show($context, $s);
        $n = count($reply['actions']) - 1;
        $open = ! $reply['actions'][$n]['endOfPlay'];
        $reply['actions'][$n] = self::wallet($reply['actions'][$n], $open ? (int) $s['play']['wallet'] : self::cents($context));
        $reply['actions'][$n]['actionComplete'] = true;

        return $reply;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<mixed>
     */
    private function spin(GameContext $context, string $mode, array $body): array
    {
        $cfg = $this->config($context);
        $bet = (int) ($body['bet'] ?? 0);
        if (! in_array($bet, array_map('intval', (array) $cfg['setup']['settings']['allowedBets']), true)) {
            return self::error('Invalid bet');
        }
        $modes = (array) ($cfg['modes'] ?? []);
        if ($mode !== '' && (! isset($modes[$mode]) || ! in_array($mode, (array) ($cfg['modes_recorded'] ?? []), true))) {
            return self::error('wrong buy params');
        }
        $cost = (int) round($bet * ($mode === '' ? 1 : (float) $modes[$mode]));
        $stake = $cost / 100;
        if ($stake > $context->balance() + 1e-9) {
            return ['message' => 'Insufficient funds.', 'occurrenceId' => sha1((string) $context->session()->token), 'code' => 'InsufficientFunds'];
        }
        $s = $this->state($context);
        $k = $bet / max(1, (int) $cfg['bet']);   // recorded at the smallest bet
        $context->placeBet($stake);
        $budget = (int) floor(min($context->bankAvailable(), $context->maxWin($stake)) * 100 / $k + 1e-9);

        // Mad Cars: a car is on the reels at this bet — on with the chain it came from
        $ride = $mode === '' ? ($s['cars'][$bet] ?? null) : null;
        $round = is_array($ride) ? PushGamingRound::query()->find($ride['round']) : null;
        $step = $round === null ? 0 : (int) $ride['next'];
        if ($round !== null && self::winOf(self::action($round, $step)) > $budget) {
            $round = null;   // more than the bank has now: a new start
            $step = 0;
        }
        if ($round === null) {
            $round = $this->library->pick((string) $cfg['game_key'], $context->rtpTarget(), $budget, $mode);
            [$round, $s] = $this->jar($cfg, $round, $s, $budget);
        }
        $chain = isset($round->steps[1]) && $round->steps[1]['cmd'] === 'spin';
        $win = $chain ? self::winOf(self::action($round, $step)) : $round->win;
        $paid = $context->awardWin((int) round($win * $k) / 100);
        $context->recordRound(new SpinResult($stake, $paid, [], [], $mode === '' ? 'spin' : 'buy', ['pushgaming_round' => $round->id]),
            (string) json_encode(['round' => $round->id, 'step' => $step, 'bet' => $bet, 'mode' => $mode]));

        $cars = (array) ($s['cars'] ?? []);
        if ($chain && isset($round->steps[$step + 1])) {
            $cars[$bet] = ['round' => $round->id, 'next' => $step + 1];
        } elseif ($mode === '') {
            unset($cars[$bet]);
        }
        $id = (int) ($s['id'] ?? 0) + 1;
        $s = ['cars' => $cars, 'id' => $id, 'play' => [
            'k' => $k, 'bet' => $bet, 'mode' => $mode, 'id' => $id, 'chain' => $chain,
            'wallet' => self::cents($context) - (int) round($paid * 100),   // after the bet, before the win
            'shown' => [['round' => $round->id, 'step' => $step]],
        ]] + $s;
        if (isset($body['minimumGambleMultiplier'])) {   // Mystery Museum
            $s['play']['museum'] = $this->museum->start($mode, $bet, (int) round($paid * 100), (bool) ($body['gambleEnabled'] ?? false), (int) $body['minimumGambleMultiplier']);
        }
        $context->statePut(['push' => $s]);

        return $this->show($context, $s);
    }

    /**
     * An option taken where the round waits for one.
     *
     * @return array<mixed>
     */
    private function choose(GameContext $context, int $option): array
    {
        $s = $this->state($context);
        $play = $s['play'] ?? null;
        $at = is_array($play) ? end($play['shown']) : false;
        $round = $at ? PushGamingRound::query()->find($at['round']) : null;
        $i = $at ? (int) $at['step'] + 1 : 0;
        if ($round === null || ! empty($play['chain']) || ! isset($round->steps[$i])) {
            return self::error('No choice to make');
        }
        $before = self::action($round, $i - 1);
        $recorded = (int) substr((string) $round->steps[$i]['cmd'], strlen('choice:'));
        $reply = self::action($round, $i);
        if (isset(PushGamingLiveClient::steps($reply)[0]['pickIndex'])) {
            // cards face down: the recorded one goes where the player picks
            $layout = $this->lay((int) (self::lastStep($before)['picksRemaining'] ?? 0) > 0 ? (array) ($at['layout'] ?? [0, 1, 2, 3]) : [0, 1, 2, 3], $recorded, $option);
            if ($layout === null || ((int) (self::lastStep($before)['picksRemaining'] ?? 0) > 0 && ! (self::lastStep(self::laid($before, (array) ($at['layout'] ?? [0, 1, 2, 3])))['canPick'][$option] ?? false))) {
                return self::error('wrong option');
            }
            $s['play']['shown'][] = ['round' => $round->id, 'step' => $i, 'layout' => $layout, 'shift' => (int) ($at['shift'] ?? 0)];
        } elseif ($option === $recorded) {
            $s['play']['shown'][] = ['round' => $round->id, 'step' => $i, 'shift' => (int) ($at['shift'] ?? 0)];
        } else {
            $next = $this->branch($context, $round, $i, $option, $s['play']);
            if ($next === null) {
                return self::error('wrong option');
            }
            $s['play']['shown'][] = $next;
        }
        $s['id'] = (int) $s['id'] + 1;
        $context->statePut(['push' => $s]);

        return $this->show($context, $s);
    }

    /**
     * Where each of the four recorded cards lies on the player's table (recorded
     * place => shown place) once the recorded card `$recorded` is to be the one
     * at `$option`, the ones laid before staying put.
     *
     * @param  list<int>  $layout
     * @return list<int>|null
     */
    private function lay(array $layout, int $recorded, int $option): ?array
    {
        $other = array_search($option, $layout, true);
        if ($other === false || ! isset($layout[$recorded])) {
            return null;
        }
        [$layout[$recorded], $layout[$other]] = [$option, $layout[$recorded]];

        return $layout;
    }

    /**
     * The next action of a round recorded with `$option` taken at the same choice
     * as before step `$i` of `$round` ({@see choiceKey}), drawn at random — the
     * game's own odds down that way — among those the bank can pay. The
     * difference in win is paid or taken back now, a round of its own.
     *
     * @param  array<string, mixed>  $play
     * @return array{round: int, step: int, shift: int}|null
     */
    private function branch(GameContext $context, PushGamingRound $round, int $i, int $option, array $play): ?array
    {
        $before = self::action($round, $i - 1);
        if (! in_array($option, PushGamingLiveClient::options($before), true)) {
            return null;
        }
        $k = (float) $play['k'];
        $rest = $round->win - self::winOf($before);
        $all = collect(self::continuations($round->game_key))->where('option', $option);
        $found = $all->where('key', self::choiceKey($before));
        if ($found->isEmpty()) {
            $found = $all;
        }
        if ($found->isEmpty()) {
            return null;
        }
        $budget = (int) floor(min($context->bankAvailable(), $context->maxWin($play['bet'] / 100)) * 100 / $k + 1e-9);
        $fits = $found->filter(fn (array $o) => $budget >= $o['rest'] - $rest);
        $pick = $fits->isNotEmpty() ? $fits->random() : $found->sortBy('rest')->first();
        $delta = (int) round(($pick['rest'] - $rest) * $k) / 100;
        $paid = $delta > 0 ? $context->awardWin($delta) : 0.0;
        if ($delta < 0) {
            $context->clawback(-$delta);
        }
        if ($delta != 0) {
            $context->recordRound(new SpinResult(max(0.0, -$delta), $paid, [], [], 'choice', ['pushgaming_round' => $pick['id']]),
                (string) json_encode(['round' => $pick['id'], 'from' => $round->id, 'option' => $option]));
        }
        $at = end($play['shown']);

        // the wins shown go on from this play's own total
        return ['round' => $pick['id'], 'step' => $pick['step'], 'shift' => (int) ($at['shift'] ?? 0) + self::winOf($before) - $pick['before']];
    }

    /**
     * Every recorded step after a gamble of a game's library.
     *
     * @return list<array{id: int, step: int, option: int, key: string, before: int, rest: int}>
     */
    public static function continuations(string $game): array
    {
        return Cache::remember("pushgaming:branches:{$game}", 3600, function () use ($game) {
            $found = [];
            foreach (PushGamingRound::query()->where('game_key', $game)->where('mode', 'not like', '~%')->where('feature', true)
                ->select(['id', 'win', 'steps'])->lazyById(100) as $r) {
                foreach ($r->steps as $j => $st) {
                    if ($j > 0 && str_starts_with((string) $st['cmd'], 'choice:')) {
                        $prev = self::action($r, $j - 1);
                        $found[] = ['id' => $r->id, 'step' => $j, 'option' => (int) substr((string) $st['cmd'], strlen('choice:')),
                            'key' => self::choiceKey($prev), 'before' => self::winOf($prev), 'rest' => $r->win - self::winOf($prev)];
                    }
                }
            }

            return $found;
        });
    }

    /** What a gamble stands at: the free spins won so far, their kind and the wheel. @param array<string, mixed> $action */
    public static function choiceKey(array $action): string
    {
        $s = self::lastStep($action);

        return implode('|', [$s['freeSpinsTypeAfter'] ?? $s['gamblingScattersType'] ?? '', $s['freeSpinsCountAfter'] ?? $s['freeSpinsWin'] ?? '', $s['gamblingVariant'] ?? '']);
    }

    /**
     * Mystery Museum's gamble, or its bonus game bought with a big win.
     *
     * @param  array<string, mixed>  $body
     * @return array<mixed>
     */
    private function gamble(GameContext $context, string $action, array $body): array
    {
        $s = $this->state($context);
        if (empty($s['play']['museum'])) {
            return self::error('No choice to make');
        }
        $cfg = $this->config($context);
        $museum = $this->museum->choose($context, $s['play']['museum'], $action, $body, (string) $cfg['game_key'], (int) $cfg['bet']);
        if ($museum === null) {
            return self::error('wrong input param');
        }
        $s['play']['museum'] = $museum;
        $s['id'] = (int) $s['id'] + 1;
        $context->statePut(['push' => $s]);

        return $this->show($context, $s);
    }

    /**
     * Jammin' Jars 2: a spin that fills the Giga Jar can only be served when the
     * player's own vinyls fill it, and has to be then. The recorded rounds that do
     * are a mode of their own ({@see JAR_MODE}).
     *
     * @param  array<string, mixed>  $cfg
     * @param  array<string, mixed>  $s
     * @return array{0: PushGamingRound, 1: array<string, mixed>}
     */
    private function jar(array $cfg, PushGamingRound $round, array $s, int $budget): array
    {
        [$before, $after] = self::vinyls(self::action($round, 0));
        if ($before === null || $after === null) {
            return [$round, $s];
        }
        $had = (int) ($s['jar'] ?? 0);
        $size = (int) $before['goldVinylCollected'] + (int) $before['collectiblesNeededForNextLevel'];
        $has = $had + max(0, (int) $after['goldVinylCollected'] - (int) $before['goldVinylCollected']);
        if ($has >= $size) {
            $full = $this->library->stats((string) $cfg['game_key'], self::JAR_MODE)['rounds'] > 0
                ? $this->library->pick((string) $cfg['game_key'], 100.0, $budget, self::JAR_MODE) : null;
            if ($full !== null) {
                return [$full, ['jar' => 0, 'jar_was' => $size - 1] + $s];
            }
            $has = $size - 1;   // none recorded: the last vinyl stays out
        }

        return [$round, ['jar' => $has, 'jar_was' => $had] + $s];
    }

    /** @param array<string, mixed> $action @return array{0: array<string, int>|null, 1: array<string, int>|null} */
    private static function vinyls(array $action): array
    {
        return [$action['state']['gigaJarLevelBeforeAction'] ?? null, $action['state']['gigaJarLevelAfterAction'] ?? null];
    }

    /**
     * The play as its replies show it: every action so far, × the bet.
     *
     * @param  array<string, mixed>  $s
     * @return array{actions: list<array<string, mixed>>}
     */
    private function show(GameContext $context, array $s): array
    {
        $cfg = $this->config($context);
        $play = $s['play'];
        $k = (float) $play['k'];
        $rounds = PushGamingRound::query()->findMany(array_unique(array_column($play['shown'], 'round')))->keyBy('id');
        $actions = [];
        foreach ($play['shown'] as $n => $at) {
            $a = self::action($rounds[$at['round']], (int) $at['step']);
            if (isset($at['layout'])) {
                $a = self::laid($a, $at['layout']);
            }
            $a = self::shift($a, (int) ($at['shift'] ?? 0));
            $a = self::scale($a, $k, (array) ($cfg['money'] ?? []), (array) ($cfg['money_not'] ?? []));
            $a = self::rekey($a, (int) $cfg['bet'], (int) $play['bet']);
            $a = $this->carried($a, $s);
            $a = ['actionId' => $play['id'] + $n, 'playId' => $play['id'], 'prevActionId' => max(0, $play['id'] + $n - 1)] + $a;
            $actions[] = self::wallet($a, (int) $play['wallet']);
        }
        if (! empty($play['museum'])) {
            $actions = $this->museum->show($actions, $play['museum'], $k, (int) $cfg['bet'], (int) $play['id'],
                fn (array $a) => self::scale($a, $k, (array) ($cfg['money'] ?? []), (array) ($cfg['money_not'] ?? [])));
        }

        return ['actions' => $actions];
    }

    /** What the player carries, on an action. @param array<string, mixed> $a @param array<string, mixed> $s @return array<string, mixed> */
    private function carried(array $a, array $s): array
    {
        [$before, $after] = self::vinyls($a);
        if ($before !== null && $after !== null) {
            $size = (int) $before['goldVinylCollected'] + (int) $before['collectiblesNeededForNextLevel'];
            $full = $before['level'] !== $after['level'];
            $was = empty($s['play']) ? (int) ($s['jar'] ?? 0) : (int) ($s['jar_was'] ?? 0);
            $a['state']['gigaJarLevelBeforeAction'] = ['goldVinylCollected' => $was, 'collectiblesNeededForNextLevel' => $size - $was] + $before;
            if (! $full) {
                $has = (int) ($s['jar'] ?? 0);
                $a['state']['gigaJarLevelAfterAction'] = ['goldVinylCollected' => $has, 'collectiblesNeededForNextLevel' => $size - $has] + $after;
            }
        }
        if (isset($a['defaultLastStepState']) && array_key_exists('cars', (array) $a['defaultLastStepState'])) {
            // the cars on the reels at each bet played
            $states = array_values(array_filter((array) ($a['lastStepStates'] ?? []), fn ($l) => ! isset($s['cars'][$l['totalBet']])));
            foreach ((array) ($s['cars'] ?? []) as $bet => $ride) {
                $round = PushGamingRound::query()->find($ride['round']);
                $saved = $round === null ? null : (self::action($round, (int) $ride['next'] - 1)['lastStepStates'][0] ?? null);
                if ($saved !== null) {
                    $states[] = ['totalBet' => (int) $bet] + $saved;
                }
            }
            $a['lastStepStates'] = $states;
        }

        return $a;
    }

    /** A Dinopolis action with its cards laid out as the player sees them. @param array<string, mixed> $a @param list<int> $layout @return array<string, mixed> */
    private static function laid(array $a, array $layout): array
    {
        foreach ($a['steps'] as $n => $step) {
            if (! isset($step['pickIndex'])) {
                continue;
            }
            foreach (['revealed', 'canPick'] as $f) {
                if (is_array($step[$f] ?? null) && count($step[$f]) === count($layout)) {
                    $cards = [];
                    foreach ($layout as $from => $to) {
                        $cards[$to] = $step[$f][$from];
                    }
                    ksort($cards);
                    $a['steps'][$n][$f] = array_values($cards);
                }
            }
            $a['steps'][$n]['pickIndex'] = $layout[(int) $step['pickIndex']];
        }

        return $a;
    }

    /** An action grafted from another round: its running totals moved to this play's. @param array<string, mixed> $a @return array<string, mixed> */
    private static function shift(array $a, int $by): array
    {
        if ($by === 0) {
            return $a;
        }
        $a['cumulativeWin'] = (int) $a['cumulativeWin'] + $by;
        if (isset($a['state']['totalWin'])) {
            $a['state']['totalWin'] = (int) $a['state']['totalWin'] + $by;
        }
        foreach ((array) ($a['steps'] ?? []) as $n => $step) {
            if (isset($step['cumulativeWin'])) {
                $a['steps'][$n]['cumulativeWin'] = (int) $step['cumulativeWin'] + $by;
            }
        }

        return $a;
    }

    /**
     * A reply's money fields × `$k`: by name, or by path (as a calibration names them).
     *
     * @param  array<mixed>  $node
     * @param  list<string>  $money  paths besides
     * @param  list<string>  $not  paths that are not, whatever their name
     * @return array<mixed>
     */
    public static function scale(array $node, float $k, array $money = [], array $not = []): array
    {
        if ($k == 1.0) {
            return $node;
        }
        $money = array_flip($money);
        $not = array_flip($not);
        $walk = function (array $node, string $path) use (&$walk, $money, $not, $k): array {
            $list = array_is_list($node);
            foreach ($node as $key => $v) {
                $p = $list ? "{$path}[]" : ($path === '' ? (string) $key : "{$path}.{$key}");
                if (is_array($v)) {
                    $node[$key] = $walk($v, $p);
                } elseif ((is_int($v) || is_float($v)) && ! isset($not[$p]) && (isset($money[$p]) || (! $list && in_array($key, self::MONEY, true)))) {
                    $node[$key] = is_int($v) ? (int) round($v * $k) : round($v * $k, 2);
                }
            }

            return $node;
        };

        return $walk($node, '');
    }

    /** `betsArray` is by bet: the recorded bet's entry becomes the player's. @param array<mixed> $node @return array<mixed> */
    private static function rekey(array $node, int $from, int $to): array
    {
        if ($from === $to) {
            return $node;
        }
        foreach ($node as $key => $v) {
            if ($key === 'betsArray' && is_array($v) && isset($v[$from])) {
                $node[$key] = [$to => $v[$from]] + array_diff_key($v, [$from => 1]);
            } elseif (is_array($v)) {
                $node[$key] = self::rekey($v, $from, $to);
            }
        }

        return $node;
    }

    /** @param array<string, mixed> $a @return array<string, mixed> */
    public static function wallet(array $a, int $cents): array
    {
        return ['walletData' => ['walletBalance' => $cents, 'walletFunds' => [['balance' => $cents, 'type' => 'CASH']]], 'timestamp' => now()->utc()->format('Y-m-d\TH:i:s.u\Z')] + $a;
    }

    /** @return array<string, mixed> */
    public static function action(PushGamingRound $round, int $step): array
    {
        return (array) json_decode((string) ($round->steps[$step]['reply'] ?? '[]'), true);
    }

    /** @param array<string, mixed> $action @return array<string, mixed> */
    private static function lastStep(array $action): array
    {
        $steps = PushGamingLiveClient::steps($action);

        return (array) end($steps);
    }

    /** @param array<string, mixed> $action */
    private static function winOf(array $action): int
    {
        return (int) ($action['cumulativeWin'] ?? 0);
    }

    /** @return array<string, mixed> */
    private static function error(string $message): array
    {
        return ['message' => $message, 'details' => ['code' => ['invalid_request']]];
    }

    private static function cents(GameContext $context): int
    {
        return (int) round($context->balance() * 100);
    }

    /** @return array<string, mixed> */
    private function state(GameContext $context): array
    {
        return (array) ($context->stateGet('push') ?? []);
    }

    /** @return array<string, mixed> */
    private function config(GameContext $context): array
    {
        return (array) ($context->config()->bonusConfig()['pushgaming'] ?? []);
    }
}
