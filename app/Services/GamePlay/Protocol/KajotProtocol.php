<?php

namespace App\Services\GamePlay\Protocol;

use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Kkm\KajotLibrary;
use App\Services\GamePlay\SpinResult;

/**
 * Kajot's game server, our side: the REST calls the client makes to
 * `/kajot/{session}/engine?<path>` (JSON back, form posts in).
 *
 *   GET  /api/environment/casinos/0/games/<id>/settings   the recorded setup, our balance
 *   POST /api/1/casinos/0/games/<id>/sessions             the same (the session)
 *   POST /api/1/casinos/0/sessions/<sid>/rounds/<n>/add   {atomic_bet, denominator, …}: stake
 *        taken, a round drawn from the outcome library ({@see KajotLibrary}), its whole
 *        win paid (free spins included) — its reply served, scaled to the stake
 *   POST …/rounds/<n>/update    the client's progress through the round: an ack
 *   GET  …/balance              balance
 *   …/sessions/<sid> (close), …/regulations/…: an ack
 *
 * Money: `balance` is cents; `atomic_bet` is the stake in cents (the credit bet ×
 * the coin, `denominator`). Rounds are recorded at the smallest stake; a reply
 * served at stake s has every win × s / that stake.
 */
class KajotProtocol
{
    /** Win amounts in a reply, at any depth. */
    private const array WIN_KEYS = ['win', 'totalWin', 'bonusWin', 'fsWin', 'fs_win', 'totalFsWin', 'jackpotWin'];

    public function __construct(private readonly KajotLibrary $library) {}

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function dispatch(GameContext $context, string $method, string $path, array $params): array
    {
        $path = (string) preg_replace('#\?.*$#', '', $path);

        return match (true) {
            (bool) preg_match('#/games/[\w-]+/settings$#', $path) => $this->setup($context, 'settings'),
            (bool) preg_match('#/games/[\w-]+/sessions$#', $path) => $this->setup($context, 'init'),
            (bool) preg_match('#/rounds/(\d+)/add$#', $path, $m) => $this->add($context, (int) $m[1], $params),
            (bool) preg_match('#/rounds/(\d+)/update$#', $path, $m) => $this->ack($context, ['round_id' => (int) $m[1]]),
            default => $this->ack($context),
        };
    }

    /** @return array<string, mixed> */
    private function setup(GameContext $context, string $which): array
    {
        $cfg = $this->config($context);
        $reply = (array) ($cfg[$which] ?? $cfg['init'] ?? []);
        $state = (array) $context->stateGet('kajot_session', []);
        if (isset($state['matrix'])) {
            $reply['matrix'] = $state['matrix'];
        }

        return array_merge($reply, ['success' => 1, 'balance' => $this->cents($context), 'last_round' => null]);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function add(GameContext $context, int $n, array $params): array
    {
        $cfg = $this->config($context);
        $logic = (array) ($cfg['init']['logic'] ?? []);
        $atomic = (int) ($params['atomic_bet'] ?? 0);
        $den = max(1, (int) ($params['denominator'] ?? 1));
        $bets = array_map('intval', (array) ($logic['bet_set'] ?? []));
        $coins = array_map('intval', (array) ($logic['coins'] ?? [1]));
        if ($atomic <= 0 || $atomic % $den !== 0 || ! in_array($atomic / $den, $bets, false) || ! in_array($den, $coins, true)) {
            return $this->error($context, 'Invalid bet');
        }
        $stake = round($atomic / 100, 2);
        if ($stake > $context->balance() + 1e-9) {
            return $this->error($context, 'Insufficient funds', 'NO_CREDIT');
        }
        $context->placeBet($stake);
        $recorded = max(1, (int) ($cfg['stake'] ?? 10));
        $k = $atomic / $recorded;
        $budget = min($context->bankAvailable(), $context->maxWin($stake));
        $round = $this->library->pick((string) $cfg['game_key'], $context->rtpTarget(), (int) floor($budget * 100 / $k + 1e-9));
        $win = round($round->win * $k / 100, 2);
        $paid = $context->awardWin($win);
        $context->recordRound(new SpinResult($stake, $paid, [], [], 'bet', ['kajot_round' => $round->id]),
            (string) json_encode(['round' => $round->id, 'atomic_bet' => $atomic, 'denominator' => $den]));

        $reply = (array) json_decode((string) $round->steps[0]['reply'], true);
        // the balance before this round's win: the client adds the win itself as the round ends
        $cents = $this->cents($context) - (int) round($paid * 100);
        $result = self::scale((array) ($reply['result'] ?? []), $k);
        $result = array_merge($result, ['credit' => $cents, 'bet' => $atomic, 'denominator' => $den]);
        foreach ((array) ($result['freeSpinResults'] ?? []) as $i => $fs) {
            if (is_array($fs) && is_array($fs['state'] ?? null)) {
                $result['freeSpinResults'][$i]['state'] = array_merge($fs['state'], ['credit' => $cents, 'bet' => $atomic]);
            }
        }
        $matrix = $result['reelMatrix'][0] ?? null;
        $context->statePut(['kajot_session' => ['matrix' => ['position' => $result['position'] ?? [0, 0, 0, 0, 0], 'reelMatrix' => $matrix]]]);

        return array_merge($reply, ['success' => 1, 'round_id' => $n, 'balance' => $cents, 'result' => $result, 'ended' => true]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function ack(GameContext $context, array $extra = []): array
    {
        return ['success' => 1] + $extra + ['balance' => $this->cents($context), 'currency' => ' '];
    }

    /** @return array<string, mixed> */
    private function error(GameContext $context, string $message, string $code = 'BAD_REQUEST'): array
    {
        return ['success' => 0, 'error' => $code, 'message' => $message, 'balance' => $this->cents($context)];
    }

    private function cents(GameContext $context): int
    {
        return (int) round($context->balance() * 100);
    }

    /**
     * Every win amount × `$k`, at any depth (lineWins, freeSpinResults…).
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
            if ($key === 'serviceMenu' && is_array($v)) {   // Joker Boom Plus: the round in brief — its money in lists
                foreach (['bets', 'wins', 'bonuses', 'totals'] as $list) {
                    if (is_array($v[$list] ?? null)) {
                        $v[$list] = array_map(fn ($x) => is_numeric($x) ? (int) round((float) $x * $k) : $x, $v[$list]);
                    }
                }
                $node[$key] = $v;
            } elseif (is_array($v)) {
                $node[$key] = self::scale($v, $k);
            } elseif (is_string($key) && in_array($key, self::WIN_KEYS, true) && is_numeric($v)) {
                $node[$key] = (int) round((float) $v * $k);
            }
        }

        return $node;
    }

    /** @return array<string, mixed> */
    private function config(GameContext $context): array
    {
        return (array) ($context->config()->bonusConfig()['kajot'] ?? []);
    }
}
