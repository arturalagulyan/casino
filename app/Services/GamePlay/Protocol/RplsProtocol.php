<?php

namespace App\Services\GamePlay\Protocol;

use App\Services\GamePlay\Engine\SlotEngine;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Rpls\RplsLibrary;
use App\Services\GamePlay\SpinResult;

/**
 * The "rpls" game server (Aristocrat's Pompeii and Wild Splash on wrapper2.html),
 * our side: JSON POSTed to `/rpls/{session}/spin?action=…`, answered
 * `{"result":{…},"error":null,"code":200}`.
 *
 *   init           the recorded init with our balance (cents)
 *   get {bet}      stake: lines × bet cents; a round from the outcome library
 *                  ({@see RplsLibrary}), its whole win paid; its reply served (its free
 *                  games are in it) — credits shown without the win until it is taken
 *   take           the win banked (already paid)
 *   double / quad  double (red / black) or × 4 (a suit: two doubles) the win not taken,
 *                  or lose it ({@see SlotEngine::gamble})
 *
 * Rounds are recorded at bet 1 and served × the bet: every number whose key names
 * a win (win, total_win, at any depth) is × it.
 */
class RplsProtocol
{
    public function __construct(private readonly RplsLibrary $library) {}

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function dispatch(GameContext $context, string $action, array $body): array
    {
        $result = match ($action) {
            'init' => $this->init($context),
            'get' => $this->get($context, $body),
            'take' => $this->take($context),
            'double', 'quad' => $this->gamble($context, $action),
            default => null,
        };
        if ($result === null || isset($result['error'])) {
            return ['result' => null, 'error' => $result['error'] ?? 'unknown action', 'code' => 400];
        }

        return ['result' => $result, 'error' => null, 'code' => 200];
    }

    /** @return array<string, mixed> */
    private function init(GameContext $context): array
    {
        $g = (array) ($context->stateGet('rpls') ?? []);   // a win not taken: the client takes it
        $init = (array) ($this->config($context)['init'] ?? []);
        $credits = $this->cents($context->balance() - (float) ($g['pending'] ?? 0));
        $init['extra'] = array_merge((array) ($init['extra'] ?? []), ['total_win' => (int) round((float) ($g['pending'] ?? 0) * 100), 'double_step' => 0]);

        return array_merge($init, ['credits' => $credits, 'balance' => $credits]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function get(GameContext $context, array $body): array
    {
        $cfg = $this->config($context);
        $bet = (int) ($body['bet'] ?? 0);
        if (! in_array($bet, array_map('intval', (array) ($cfg['bets'] ?? [1])), true) || (int) ($body['line'] ?? 0) !== (int) $cfg['lines']) {
            return ['error' => 'wrong bet'];
        }
        $stake = round((int) $cfg['cost'] * $bet / 100, 2);
        if ($stake > $context->balance() + 1e-9) {
            return ['error' => 'not enough money'];
        }
        $context->placeBet($stake);
        $budget = min($context->bankAvailable(), $context->maxWin($stake));
        $round = $this->library->pick((string) $cfg['game_key'], $context->rtpTarget(), (int) floor($budget * 100 / $bet + 1e-9));
        $result = self::scale((array) (json_decode((string) $round->steps[0]['reply'], true)['result'] ?? []), $bet);
        $win = round($round->win * $bet / 100, 2);
        $paid = $context->awardWin($win);
        $context->recordRound(new SpinResult($stake, $paid, [], [], 'bet', ['rpls_round' => $round->id]),
            (string) json_encode(['round' => $round->id, 'bet' => $bet]));
        $context->statePut(['rpls' => $win > 0 ? ['pending' => $win, 'step' => 0] : null]);
        $credits = $this->cents($context->balance() - $win);
        $result['extra'] = array_merge((array) ($result['extra'] ?? []), ['bet' => $bet]);

        return array_merge($result, ['credits' => $credits, 'balance' => $credits]);
    }

    /** @return array<string, mixed> */
    private function take(GameContext $context): array
    {
        $context->statePut(['rpls' => null]);
        $credits = $this->cents($context->balance());
        $init = (array) ($this->config($context)['init'] ?? []);

        return array_merge($init, ['spin' => null, 'credits' => $credits, 'balance' => $credits,
            'extra' => array_merge((array) ($init['extra'] ?? []), ['total_win' => 0, 'double_step' => 0])]);
    }

    /** @return array<string, mixed> */
    private function gamble(GameContext $context, string $action): array
    {
        $g = (array) ($context->stateGet('rpls') ?? []);
        $amount = (float) ($g['pending'] ?? 0);
        if ($amount <= 0) {
            return ['error' => 'nothing to gamble'];
        }
        $won = true;
        $now = $amount;
        foreach ($action === 'quad' ? [1, 2] : [1] as $step) {
            $won = app(SlotEngine::class)->gamble($context, $now)['won'];
            $won ? $context->awardWin($now) : $context->clawback($now);
            $context->recordRound(new SpinResult($won ? 0.0 : $now, $won ? $now * 2 : 0.0, [], [], 'gamble'),
                (string) json_encode(['gamble' => $won ? 'won' : 'lost', 'amount' => $now, 'action' => $action]));
            if (! $won) {
                break;
            }
            $now = round($now * 2, 2);
        }
        $now = $won ? $now : 0.0;
        $context->statePut(['rpls' => $won ? ['pending' => $now, 'step' => (int) ($g['step'] ?? 0) + 1] : null]);
        $credits = $this->cents($context->balance() - $now);
        $init = (array) ($this->config($context)['init'] ?? []);

        return array_merge($init, ['spin' => null, 'credits' => $credits, 'balance' => $credits,
            'extra' => array_merge((array) ($init['extra'] ?? []), ['total_win' => $this->cents($now), 'double_step' => (int) ($g['step'] ?? 0) + 1])]);
    }

    /**
     * Wins × the bet: every number whose key names a win, at any depth.
     *
     * @param  array<mixed>  $node
     * @return array<mixed>
     */
    public static function scale(array $node, int $bet): array
    {
        if ($bet === 1) {
            return $node;
        }
        foreach ($node as $k => $v) {
            if (is_string($k) && stripos($k, 'win') !== false && is_numeric($v) && ! is_bool($v)) {
                $node[$k] = is_float($v + 0) ? round($v * $bet, 2) : (int) $v * $bet;
            } elseif (is_array($v)) {
                $node[$k] = self::scale($v, $bet);
            }
        }

        return $node;
    }

    private function cents(float $money): int
    {
        return (int) round(max(0.0, $money) * 100);
    }

    /** @return array<string, mixed> */
    private function config(GameContext $context): array
    {
        return (array) ($context->config()->bonusConfig()['rpls'] ?? []);
    }
}
