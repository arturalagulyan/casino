<?php

namespace App\Services\GamePlay\Protocol;

use App\Models\NolimitRound;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Nolimit\NolimitLibrary;
use App\Services\GamePlay\Nolimit\NolimitLiveClient;
use App\Services\GamePlay\SpinResult;
use Illuminate\Support\Facades\Cache;

/**
 * Nolimit City's game server, for clients mirrored from Betboy: whole rounds
 * recorded on demo sessions at the smallest bet, served × the player's bet
 * ({@see NolimitLiveClient} for the wire).
 *
 * A round's win is paid when it starts; until it is over the replies show the
 * balance after the bet, as the provider's do, and the last one the balance with
 * the win. Each zeroBet shows the round's next recorded step.
 *
 * Where the player picks (Deadwood's and Infectious 5's free spins, San Quentin
 * 2's bonus: start or gamble) the other option than the recorded one is a real
 * branch: the round goes on with one recorded that way from the same standing
 * ({@see branch}).
 */
class NolimitProtocol
{
    /** Money fields, by name, wherever they are in a reply. */
    private const array MONEY = ['amount', 'multipliedAmount', 'accumulatedRoundWin', 'accumulatedFSWin', 'playedBetValue', 'totalBetWayWinnings', 'totalSpinWinnings',
        'thisAvalancheWinnings', 'totalAvalancheRoundWinnings', 'fsRoundWin', 'spinWin', 'win', 'winnings', 'extraSpinCost'];

    /** Those that run on over the round: a grafted step's go on from this round's own. */
    private const array RUNNING = ['accumulatedRoundWin', 'winnings'];

    /** What needs Nolimit's own servers (their winners' feed and replays, action spins, vouchers). */
    private const array NOT_OURS = ['NOLIMIT_WINNERS', 'ACTION_SPINS', 'NOLIMIT_BONUS', 'NOLIMIT_VOUCHER', 'REPLAY'];

    public function __construct(private readonly NolimitLibrary $library) {}

    /**
     * @param  array<string, mixed>  $message  what the client sent, unscrambled
     * @return array<string, mixed>
     */
    public function dispatch(GameContext $context, array $message): array
    {
        $content = (array) ($message['content'] ?? []);
        $id = $message['id'] ?? '';   // the newer clients (Flight Mode) match a reply to its request by it

        return ['id' => is_scalar($id) ? $id : ''] + match ((string) ($message['type'] ?? '')) {
            'init' => $this->init($context),
            'balance' => $this->balances($context->balance()),
            'normal' => match ((string) ($content['type'] ?? '')) {
                'normalBet' => $this->spin($context, (string) ($content['bet'] ?? ''), ''),
                'featureBet' => $this->spin($context, (string) ($content['bet'] ?? ''), (string) ($content['featureName'] ?? '-')),
                'zeroBet' => $this->next($context, (array) ($content['playerInteraction'] ?? [])),
                default => self::error('wrong bet type'),
            },
            default => self::error('wrong message'),
        };
    }

    /** @return array<string, mixed> */
    private function init(GameContext $context): array
    {
        // a round left open (a reload) is over: its win was paid at its bet
        $s = ['play' => null] + $this->state($context);
        $context->statePut(['nolimit' => $s]);
        $setup = $this->config($context)['setup'];
        $setup['allowedGameFeatures'] = array_values(array_diff((array) ($setup['allowedGameFeatures'] ?? []), self::NOT_OURS));
        foreach (['allowedFeatureTypes', 'allowedFeatureBets'] as $f) {
            if (isset($setup[$f])) {
                $setup[$f] = array_values(array_diff((array) $setup[$f], self::NOT_OURS));
            }
        }
        $setup['gameClientConfiguration']['nolimitWinnersEnabled'] = false;
        if (isset($setup['featureBetLevels'])) {
            $setup['featureBetLevels'] = (object) array_intersect_key((array) $setup['featureBetLevels'], array_flip($this->offered($context)));
        }
        $setup['betLevels'] = $this->betLevels($context, (string) ($s['bet'] ?? $setup['betLevels']['bet']));

        return $this->buys($context, $this->balances($context->balance()) + $setup);
    }

    /** @return array<string, mixed> */
    private function spin(GameContext $context, string $bet, string $mode): array
    {
        $cfg = $this->config($context);
        $cents = (int) round((float) $bet * 100);
        if (! in_array($cents, NolimitLiveClient::levels($cfg['setup']), true)) {
            return self::error('wrong bet');
        }
        if ($mode !== '' && ! in_array($mode, $this->offered($context), true)) {
            return self::error('wrong input param');
        }
        $stake = round($cents * ($mode === '' ? 1 : (float) $cfg['modes'][$mode])) / 100;
        if ($stake > $context->balance() + 1e-9) {
            return self::error('Insufficient funds');
        }
        $k = $cents / max(1, (int) $cfg['bet']);   // recorded at the smallest bet
        $context->placeBet($stake);
        $wallet = $context->balance();
        $budget = (int) floor(min($context->bankAvailable(), $context->maxWin($stake)) * 100 / $k + 1e-9);
        $round = $this->library->pick((string) $cfg['game_key'], $context->rtpTarget(), $budget, $mode);
        $paid = $context->awardWin((int) round($round->win * $k) / 100);
        $context->recordRound(new SpinResult($stake, $paid, [], [], $mode === '' ? 'spin' : 'buy', ['nolimit_round' => $round->id]),
            (string) json_encode(['round' => $round->id, 'bet' => $cents, 'mode' => $mode]));
        $s = ['bet' => number_format($cents / 100, 2, '.', ''),
            'play' => ['k' => $k, 'bet' => $cents, 'wallet' => $wallet, 'round' => $round->id, 'step' => 0, 'shift' => 0]];

        return $this->show($context, $round, $s);
    }

    /**
     * The round's next step.
     *
     * @param  array<string, mixed>  $interaction
     * @return array<string, mixed>
     */
    private function next(GameContext $context, array $interaction): array
    {
        $s = $this->state($context);
        $play = $s['play'] ?? null;
        $round = is_array($play) ? NolimitRound::query()->find($play['round']) : null;
        $i = is_array($play) ? (int) $play['step'] + 1 : 0;
        if ($round === null || ! isset($round->steps[$i])) {
            return self::error('no round to go on with');
        }
        $game = (array) self::reply($round, $i - 1)['game'];
        $options = NolimitLiveClient::choices($game);
        if ($options !== []) {
            $option = (int) ($interaction['selectedIndex'] ?? 0);
            if (! in_array($option, $options, true)) {
                return self::error('wrong pick');
            }
            if ($round->steps[$i]['cmd'] !== "pick:{$option}") {
                $at = $this->branch($context, $round, $i, $option, $play);
                if ($at === null) {
                    return self::error('wrong pick');
                }
                [$round, $i, $s['play']['shift']] = $at;
            }
        }
        $s['play'] = ['round' => $round->id, 'step' => $i] + $s['play'];

        return $this->show($context, $round, $s);
    }

    /**
     * A step after the same standing ({@see standing}) recorded with `$option`
     * picked, drawn at random — the game's own odds down that way — among those
     * the bank can pay. The difference in win is paid or taken back now, a round
     * of its own.
     *
     * @param  array<string, mixed>  $play
     * @return array{0: NolimitRound, 1: int, 2: int}|null the round, the step, and what its running totals are short of (cents)
     */
    private function branch(GameContext $context, NolimitRound $round, int $i, int $option, array $play): ?array
    {
        $before = (array) self::reply($round, $i - 1)['game'];
        $all = collect(self::continuations($round->game_key))->where('option', $option);
        $found = $all->where('key', self::standing($before));
        if ($found->isEmpty()) {
            $found = $all;
        }
        if ($found->isEmpty()) {
            return null;
        }
        $k = (float) $play['k'];
        $rest = $round->win - self::won($before);
        $budget = (int) floor(min($context->bankAvailable(), $context->maxWin($play['bet'] / 100)) * 100 / $k + 1e-9);
        $fits = $found->filter(fn (array $o) => $budget >= $o['rest'] - $rest);
        $pick = $fits->isNotEmpty() ? $fits->random() : $found->sortBy('rest')->first();
        $delta = (int) round(($pick['rest'] - $rest) * $k) / 100;
        $paid = $delta > 0 ? $context->awardWin($delta) : 0.0;
        if ($delta < 0) {
            $context->clawback(-$delta);
        }
        if ($delta != 0) {
            $context->recordRound(new SpinResult(max(0.0, -$delta), $paid, [], [], 'choice', ['nolimit_round' => $pick['id']]),
                (string) json_encode(['round' => $pick['id'], 'from' => $round->id, 'option' => $option]));
        }

        return [NolimitRound::query()->findOrFail($pick['id']), $pick['step'], (int) $play['shift'] + self::won($before) - $pick['before']];
    }

    /**
     * Every recorded step after a pick of a game's library.
     *
     * @return list<array{id: int, step: int, option: int, key: string, before: int, rest: int}>
     */
    public static function continuations(string $game): array
    {
        return Cache::remember("nolimit:branches:{$game}", 3600, function () use ($game) {
            $found = [];
            foreach (NolimitRound::query()->where('game_key', $game)->where('mode', 'not like', '~%')->where('feature', true)->select(['id', 'win', 'steps'])->lazyById(100) as $r) {
                foreach ($r->steps as $j => $st) {
                    if ($j > 0 && str_starts_with((string) $st['cmd'], 'pick:')) {
                        $game = (array) self::reply($r, $j - 1)['game'];
                        $found[] = ['id' => $r->id, 'step' => $j, 'option' => (int) substr((string) $st['cmd'], strlen('pick:')),
                            'key' => self::standing($game), 'before' => self::won($game), 'rest' => $r->win - self::won($game)];
                    }
                }
            }

            return $found;
        });
    }

    /** What a pick is made from: the free spins and what they start with. @param array<string, mixed> $game */
    public static function standing(array $game): string
    {
        return (string) json_encode([$game['freespinsLeft'] ?? null, $game['freespinSpinChoices'] ?? null, $game['gameSizeEnteringFreespin'] ?? null,
            $game['nextSetupLevel'] ?? null, $game['freeSpinType'] ?? null, $game['numJumpingWilds'] ?? null]);
    }

    /**
     * The step the play stands at, × the bet.
     *
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>
     */
    private function show(GameContext $context, NolimitRound $round, array $s): array
    {
        $play = $s['play'];
        $k = (float) $play['k'];
        $reply = self::reply($round, (int) $play['step']);
        $over = ! isset($round->steps[(int) $play['step'] + 1]);
        $reply = self::scale($reply, $k, (int) $play['shift'] / 100);
        if ($over) {
            $s['play'] = null;
        }
        $context->statePut(['nolimit' => $s]);
        if (isset($reply['balance']) || $over) {
            $reply = $this->balances($over ? $context->balance() : (float) $play['wallet']) + $reply;
        }

        return $this->buys($context, $reply) + ['betLevels' => $this->betLevels($context, (string) $s['bet']), 'extPlayerKey' => '', 'messages' => []];
    }

    /**
     * A reply's money fields × `$k`, its running totals `$shift` (at the recorded bet) on.
     *
     * @param  array<mixed>  $node
     * @return array<mixed>
     */
    public static function scale(array $node, float $k, float $shift = 0.0): array
    {
        if ($k == 1.0 && $shift == 0.0) {
            return $node;
        }
        $list = array_is_list($node);
        foreach ($node as $key => $v) {
            if (is_array($v)) {
                $node[$key] = self::scale($v, $k, $shift);
            } elseif (! $list && (is_int($v) || is_float($v)) && in_array($key, self::MONEY, true)) {
                $node[$key] = round(($v + (in_array($key, self::RUNNING, true) ? $shift : 0)) * $k, 2);
            }
        }

        return $node;
    }

    /** The bought features a reply lists: those we have rounds of. @param array<string, mixed> $reply @return array<string, mixed> */
    private function buys(GameContext $context, array $reply): array
    {
        if (isset($reply['game']['featureBuyTimesBetValue'])) {
            $offered = $this->offered($context);
            $reply['game']['featureBuyTimesBetValue'] = array_values(array_filter((array) $reply['game']['featureBuyTimesBetValue'], fn ($f) => in_array($f['name'], $offered, true)));
        }

        return $reply;
    }

    /** @return list<string> */
    private function offered(GameContext $context): array
    {
        return array_values((array) ($this->config($context)['modes_recorded'] ?? []));
    }

    /** @return array<string, mixed> */
    private function betLevels(GameContext $context, string $bet): array
    {
        return ['bet' => $bet] + (array) $this->config($context)['setup']['betLevels'];
    }

    /** @return array{balance: float, balances: array{TOTAL_BALANCE: float}} */
    private function balances(float $balance): array
    {
        return ['balance' => round($balance, 2), 'balances' => ['TOTAL_BALANCE' => round($balance, 2)]];
    }

    /** @return array<string, mixed> */
    public static function reply(NolimitRound $round, int $step): array
    {
        return (array) json_decode((string) ($round->steps[$step]['reply'] ?? '[]'), true);
    }

    /** What the round has won so far, cents at the recorded bet. @param array<string, mixed> $game */
    private static function won(array $game): int
    {
        return (int) round((float) ($game['accumulatedRoundWin'] ?? 0) * 100);
    }

    /** @return array<string, mixed> */
    private static function error(string $message): array
    {
        return ['error' => $message, 'message' => $message, 'code' => 'BAD_REQUEST'];
    }

    /** @return array<string, mixed> */
    private function state(GameContext $context): array
    {
        return (array) ($context->stateGet('nolimit') ?? []);
    }

    /** @return array<string, mixed> */
    private function config(GameContext $context): array
    {
        return (array) ($context->config()->bonusConfig()['nolimit'] ?? []);
    }
}
