<?php

namespace App\Services\GamePlay\PushGaming;

use App\Models\PushGamingRound;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Protocol\PushGamingProtocol;
use App\Services\GamePlay\SpinResult;

/**
 * Mystery Museum's gamble. A win of the player's trigger (5× the bet and up) can
 * be gambled: four cards, 1, 2 or 3 of them winning, for 4, 2 or 4/3 times the
 * win, as often as the player likes. From 100× the bet on the win can buy the
 * bonus game instead (free spins with three wilds, off the outcome library), the
 * rest of it banked.
 *
 * The win was paid with its spin: a gamble pays the difference or takes the win
 * back. One the bank (or the max win) cannot cover is lost, as elsewhere.
 */
class MuseumGamble
{
    /** The bonus game's price, in bets, and its rounds' library mode. */
    private const int BONUS = 100;

    private const string BONUS_MODE = 'free-spins-three-wilds';

    public function __construct(private readonly PushGamingLibrary $library) {}

    /**
     * What a spin's win can be put to.
     *
     * @return array<string, mixed>
     */
    public function start(string $mode, int $bet, int $win, bool $enabled, int $trigger): array
    {
        $on = $mode === '' ? self::offer($bet, $win, $enabled, $trigger) : '';

        return ['bet' => $bet, 'win' => $win, 'enabled' => $enabled, 'trigger' => $trigger, 'on' => $on, 'moves' => []];
    }

    /** The choice a win stands before: `bonus`, `money` or none. */
    private static function offer(int $bet, int $win, bool $enabled, int $trigger): string
    {
        return match (true) {
            $win >= self::BONUS * $bet => 'bonus',
            $enabled && $win > 0 && $win >= $trigger * $bet => 'money',
            default => '',
        };
    }

    /**
     * @param  array<string, mixed>  $m  start()'s
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|null the gamble after it; null: not a choice it has
     */
    public function choose(GameContext $context, array $m, string $action, array $body, string $game, int $recordedBet): ?array
    {
        $option = (int) ($body['option'] ?? -1);
        $win = (int) $m['win'];
        $bet = (int) $m['bet'];
        if ($m['on'] === '' || $option < 0) {
            return null;
        }
        if ($action === 'mm-bonus-game-choice') {
            if ($m['on'] !== 'bonus' || $option > 1) {
                return null;
            }
            if ($option === 0) {
                return ['on' => '', 'moves' => [...$m['moves'], ['kind' => 'bonus', 'option' => 0, 'win' => $win]]] + $m;
            }
            $price = self::BONUS * $bet;
            $context->clawback($price / 100);
            $k = $bet / max(1, $recordedBet);
            $budget = (int) floor(min($context->bankAvailable(), $context->maxWin($bet / 100)) * 100 / $k + 1e-9);
            $round = $this->library->pick($game, $context->rtpTarget(), $budget, self::BONUS_MODE);
            $paid = $context->awardWin((int) round($round->win * $k) / 100);
            $context->recordRound(new SpinResult($price / 100, $paid, [], [], 'choice', ['pushgaming_round' => $round->id]),
                (string) json_encode(['round' => $round->id, 'bonus' => true]));

            return ['on' => '', 'win' => (int) round($paid * 100), 'moves' => [...$m['moves'],
                ['kind' => 'bonus', 'option' => 1, 'round' => $round->id, 'left' => $win - $price, 'win' => (int) round($paid * 100)]]] + $m;
        }
        if ($option === 0) {
            return ['on' => '', 'moves' => [...$m['moves'], ['kind' => 'money', 'option' => 0, 'from' => $win, 'win' => $win]]] + $m;
        }
        $card = (int) ($body['cardIndex'] ?? -1);
        if ($option > 3 || $card < 0 || $card > 3 || $m['on'] !== 'money') {
            return null;
        }
        $next = self::next($win, $option);
        $won = random_int(1, 4) <= $option
            && ($next - $win) / 100 <= $context->bankAvailable() + 1e-9 && $next / 100 <= $context->maxWin($bet / 100) + 1e-9;
        if ($won) {
            $paid = $context->awardWin(($next - $win) / 100);
            $context->recordRound(new SpinResult(0.0, $paid, [], [], 'gamble', []), (string) json_encode(['gamble' => $option, 'from' => $win]));
            $next = $win + (int) round($paid * 100);
        } else {
            $context->clawback($win / 100);
            $context->recordRound(new SpinResult($win / 100, 0.0, [], [], 'gamble', []), (string) json_encode(['gamble' => $option, 'from' => $win]));
            $next = 0;
        }

        return ['win' => $next, 'on' => $won ? self::offer($bet, $next, true, 0) : '',
            'moves' => [...$m['moves'], ['kind' => 'money', 'option' => $option, 'card' => $card, 'cards' => self::cards($option, $card, $won), 'from' => $win, 'win' => $next]]] + $m;
    }

    /** The four cards turned, `$winning` of them winners (1), the player's `$card` among them or not. @return list<int> */
    private static function cards(int $winning, int $card, bool $won): array
    {
        $others = array_values(array_diff([0, 1, 2, 3], [$card]));
        shuffle($others);
        $winners = array_slice($others, 0, $winning - ($won ? 1 : 0));
        if ($won) {
            $winners[] = $card;
        }

        return array_map(fn (int $i) => in_array($i, $winners, true) ? 1 : 0, [0, 1, 2, 3]);
    }

    private static function next(int $win, int $option): int
    {
        return (int) round($win * 4 / $option);
    }

    /** What each odds would make of a win: once, and played on to the bonus game's price. @return array<string, mixed> */
    private static function odds(int $win, int $bet): array
    {
        $features = [];
        foreach ([1, 2, 3] as $option) {
            for ($n = 0, $w = $win; $w < self::BONUS * $bet && $n < 100; $n++) {
                $w = self::next($w, $option);
            }
            $features[] = ['gambleOption' => $option, 'nextWin' => self::next($win, $option), 'gamblesToWin' => $n, 'instantWinAmount' => $w, 'featureWinAmount' => $w - self::BONUS * $bet];
        }

        return ['featureType' => 'money-gamble', 'currentWin' => $win, 'gambleFeatures' => $features];
    }

    /**
     * The play's actions with the gamble on them: the offer on the spin, then one action a choice.
     *
     * @param  list<array<string, mixed>>  $actions
     * @param  array<string, mixed>  $m
     * @param  callable(array<string, mixed>): array<string, mixed>  $scale
     * @return list<array<string, mixed>>
     */
    public function show(array $actions, array $m, float $k, int $recordedBet, int $id, callable $scale): array
    {
        $bet = (int) $m['bet'];
        $start = (int) ($actions[0]['cumulativeWin'] ?? 0);
        $offer = isset($actions[0]['buyFeatureId']) ? '' : self::offer($bet, $start, (bool) $m['enabled'], (int) $m['trigger']);
        if ($m['moves'] === [] && $m['on'] === '') {
            $offer = '';
        }
        $settled = ['gamblingActivated' => (bool) $m['enabled'], 'minimumGambleMultiplier' => (int) $m['trigger']];
        $actions[0]['state'] = ['totalWin' => $start] + $settled;
        $last = count($actions[0]['steps']) - 1;
        unset($actions[0]['steps'][$last]['gambleResponse']);
        if ($offer === 'money') {
            $actions[0]['steps'][$last]['gambleResponse'] = self::odds($start, $bet);
        }
        $actions[0] = self::waits($offer) + $actions[0];
        foreach ($m['moves'] as $n => $move) {
            $win = (int) $move['win'];
            $a = ['actionId' => $id + $n + 1, 'prevActionId' => $id + $n, 'cumulativeWin' => $win, 'state' => ['totalWin' => $win] + $settled] + $actions[0];
            if ($move['kind'] === 'money') {
                $step = ['stepNumber' => 0, 'win' => $move['option'] === 0 || $win === 0 ? 0 : $win - (int) $move['from'], 'cumulativeWin' => $win,
                    'gameMode' => 'money-gamble-choice', 'gambleOption' => $move['option'], 'gambleTotalBet' => (int) $move['from']];
                $on = '';
                if ($move['option'] > 0) {
                    $step += ['cardIndex' => $move['card'], 'cardIndices' => $move['cards']];
                    $on = $win > 0 ? self::offer($bet, $win, true, 0) : '';
                    if ($on !== '') {
                        $step['gambleResponse'] = self::odds($win, $bet);
                    }
                }
                $actions[] = ['actionName' => 'mm-money-gamble-choice', 'steps' => [$step]] + self::waits($on) + $a;

                continue;
            }
            $steps = [['stepNumber' => 0, 'win' => 0, 'cumulativeWin' => $move['option'] === 0 ? $win : 0, 'gameMode' => 'bonus-game-choice',
                'featureType' => 'bonus-game-gamble', 'bonusGameGambleOption' => $move['option']] + ($move['option'] === 1 ? ['leftover' => $move['left']] : [])];
            $round = isset($move['round']) ? PushGamingRound::query()->find($move['round']) : null;
            if ($round !== null) {
                $bonus = $scale(PushGamingProtocol::action($round, 0));
                foreach ($bonus['steps'] as $j => $step) {
                    unset($step['gambleResponse']);
                    $steps[] = ['stepNumber' => $j + 1, 'gameMode' => $j === 0 ? 'bonus-game' : $step['gameMode'], 'leftover' => $move['left']] + $step;
                }
            }
            $actions[] = ['actionName' => 'mm-bonus-game-choice', 'steps' => $steps, 'actionComplete' => $win === 0] + self::waits('') + $a;
        }

        return $actions;
    }

    /** @return array<string, mixed> */
    private static function waits(string $offer): array
    {
        return match ($offer) {
            'money' => ['availableActions' => ['mm-money-gamble-choice'], 'endOfPlay' => false, 'actionComplete' => true],
            'bonus' => ['availableActions' => ['mm-bonus-game-choice'], 'endOfPlay' => false, 'actionComplete' => true],
            default => ['availableActions' => ['mm-spin'], 'endOfPlay' => true],
        };
    }
}
