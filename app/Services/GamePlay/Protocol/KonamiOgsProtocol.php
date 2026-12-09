<?php

namespace App\Services\GamePlay\Protocol;

use App\Models\KonamiOgsRound;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\Kkm\KonamiOgsLibrary;
use App\Services\GamePlay\SpinResult;

/**
 * Konami's "All Aboard" (OGS) game server, our side — the commands the client
 * POSTs to its ENDPOINT (/konami-ogs/{session}?<command>):
 *
 *   initialize   the recorded setup, our balance
 *   play {bet, denom, event: spin}
 *                stake taken (a credit a line × bet_levels[bet] × denoms[denom]),
 *                a round drawn from the outcome library ({@see KonamiOgsLibrary}),
 *                its whole win paid; its spin reply served
 *   play {event: all_aboard | freespin}   the round's next recorded reply
 *   recall, recovery, session/…   nothing to tell
 *
 * Money: credits, a credit a cent (denoms [1]). Rounds are recorded at the
 * smallest bet (× 1); served at × k every amount is × k. The balances a reply
 * shows (finalBalance, preWinBalance, startingBalance) are ours, as far before
 * the round's end as the recording's were.
 */
class KonamiOgsProtocol
{
    /** Money amounts in a reply, at any depth. */
    private const array MONEY_KEYS = ['cost', 'win', 'totalWin', 'featureWin', 'lineWin', 'symbolWin', 'amount', 'prize', 'value'];

    /** Balances in a reply, at any depth. */
    private const array BALANCE_KEYS = ['finalBalance', 'preWinBalance', 'startingBalance', 'balance'];

    public function __construct(private readonly KonamiOgsLibrary $library) {}

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function dispatch(GameContext $context, string $command, array $body): array
    {
        return match ($command) {
            'initialize' => $this->initialize($context, $body),
            'play' => $this->play($context, $body),
            default => ['success' => true],
        };
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function initialize(GameContext $context, array $body): array
    {
        $cfg = $this->config($context);
        $context->statePut(['konami_ogs' => null]);

        return array_merge((array) $cfg['init'], ['balance' => $this->cents($context), 'session' => (string) ($body['session'] ?? ''),
            'recovery' => ['betMultiplier' => 0, 'denom' => 0], 'currency' => 'NAN']);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function play(GameContext $context, array $body): array
    {
        $cfg = $this->config($context);
        $g = $context->stateGet('konami_ogs');
        $round = is_array($g) ? KonamiOgsRound::query()->find($g['round']) : null;
        if ($round !== null && isset($round->steps[(int) $g['next']])) {   // the round's feature, on (the client sends `spin` throughout)
            $g['next'] = (int) $g['next'] + 1;
            $context->statePut(['konami_ogs' => isset($round->steps[$g['next']]) ? $g : null]);

            return $this->serve($round, (int) $g['next'] - 1, $g);
        }

        $init = (array) $cfg['init'];
        $levels = array_map('intval', (array) $init['bet_levels']);
        $denoms = array_map('intval', (array) $init['denoms']);
        $bi = $body['bet'] ?? null;
        $di = $body['denom'] ?? null;
        if (! is_int($bi) || ! isset($levels[$bi]) || ! is_int($di) || ! isset($denoms[$di])) {
            return ['error' => 'Invalid bet', 'lookup' => 0];
        }
        $k = $levels[$bi] * $denoms[$di];
        $stake = round((int) $init['numLines'] * $k / 100, 2);
        if ($stake > $context->balance() + 1e-9) {
            return ['error' => 'Insufficient Funds', 'lookup' => 1003];
        }
        // a round left open (a reload) is over: its win was paid at its spin
        $context->placeBet($stake);
        $budget = min($context->bankAvailable(), $context->maxWin($stake));
        $round = $this->library->pick((string) $cfg['game_key'], $context->rtpTarget(), (int) floor($budget * 100 / $k + 1e-9));
        $paid = $context->awardWin(round($round->win * $k / 100, 2));
        $context->recordRound(new SpinResult($stake, $paid, [], [], 'bet', ['konami_ogs_round' => $round->id]),
            (string) json_encode(['round' => $round->id, 'bet' => $levels[$bi], 'denom' => $denoms[$di]]));
        $g = ['round' => $round->id, 'next' => 1, 'k' => $k, 'final' => $this->cents($context), 'bi' => $bi, 'di' => $di];
        $context->statePut(['konami_ogs' => count($round->steps) > 1 ? $g : null]);

        return $this->serve($round, 0, $g);
    }

    /**
     * Step `$i`'s recorded reply, at × k, with our balances.
     *
     * @param  array<string, mixed>  $g
     * @return array<string, mixed>
     */
    private function serve(KonamiOgsRound $round, int $i, array $g): array
    {
        $last = (array) json_decode((string) $round->steps[count($round->steps) - 1]['reply'], true);
        $reply = (array) json_decode((string) $round->steps[$i]['reply'], true);
        $reply = self::scale($reply, (int) $g['k'], (int) $last['finalBalance'], (int) $g['final']);
        $reply['betMultiplier'] = $g['bi'];
        $reply['denom'] = $g['di'];
        $reply['betMultiplierValue'] = (int) $g['k'];

        return $reply;
    }

    /**
     * Money amounts × `$k`; balances moved to ours (`$final` where the recording
     * ended at `$recordedFinal`) — at any depth.
     *
     * @param  array<mixed>  $node
     * @return array<mixed>
     */
    public static function scale(array $node, int $k, int $recordedFinal = 0, int $final = 0): array
    {
        foreach ($node as $key => $v) {
            if (is_array($v)) {
                $node[$key] = ($key === 'matrix' || $key === 'initialInfo' || $key === 'progWins' || ! array_is_list($v))
                    ? self::scaleTree($key, $v, $k, $recordedFinal, $final)
                    : $v;
            } elseif (is_string($key) && is_numeric($v) && ! is_bool($v)) {
                if (in_array($key, self::BALANCE_KEYS, true)) {
                    $node[$key] = $final + ((int) $v - $recordedFinal) * $k;
                } elseif (in_array($key, self::MONEY_KEYS, true)) {
                    $node[$key] = (int) round((float) $v * $k);
                }
            }
        }

        return $node;
    }

    /**
     * @param  array<mixed>  $v
     * @return array<mixed>
     */
    private static function scaleTree(int|string $key, array $v, int $k, int $recordedFinal, int $final): array
    {
        if ($key === 'matrix' && array_is_list($v) && $v !== [] && ! is_array($v[0])) {   // All Aboard prizes: credits or a jackpot's name
            return array_map(fn ($x) => is_int($x) ? $x * $k : $x, $v);
        }
        if ($key === 'matrix' && array_is_list($v)) {
            return $v;   // symbols
        }

        return self::scale($v, $k, $recordedFinal, $final);
    }

    private function cents(GameContext $context): int
    {
        return (int) round($context->balance() * 100);
    }

    /** @return array<string, mixed> */
    private function config(GameContext $context): array
    {
        return (array) ($context->config()->bonusConfig()['konami_ogs'] ?? []);
    }
}
