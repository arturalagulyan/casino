<?php

namespace App\Services\GamePlay\Crash;

use App\Enums\ClientProtocol;
use App\Models\GameSession;
use App\Services\Banker;
use App\Services\GamePlay\GameConfig;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\SpinResult;
use App\Services\Ledger;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A crash player's money, as a table settles it: every call is its own DB
 * transaction on a fresh {@see GameContext} (a table lives for minutes in
 * game:socket; the wallet moves under it).
 *
 *   commit   the stakes of a round about to fly — taken (placeBet) and logged
 *   pay      a cash-out: stake × multiplier credited (awardWin) and logged
 *
 * A stake is only taken when its round takes off: a bet placed for a round
 * still taking bets, or for the next one, holds no money until then (the
 * balance shown subtracts it), so cancelling or leaving costs nothing.
 */
class CrashWallet
{
    private ?GameSession $session = null;

    public function __construct(public readonly string $token) {}

    /** The session, when it is a live crash-game one. */
    public static function find(string $token): ?GameSession
    {
        $session = GameSession::query()->where('token', $token)->where('is_active', true)
            ->with(['user.wallet', 'game.template', 'game.shop'])->first();
        if (! $session || ! $session->game || ! $session->user
            || (new GameConfig($session->game->template, $session->game))->clientProtocol() !== ClientProtocol::Crash) {
            return null;
        }

        return $session;
    }

    public function valid(): bool
    {
        return $this->load() !== null;
    }

    public function balance(): float
    {
        return $this->with(fn (GameContext $c) => $c->balance(), false) ?? 0.0;
    }

    /**
     * What the client is told about the game.
     *
     * @return array{currency: string, rtp: float, options: list<float>, min: float, max: float, default: float, max_win: float, user: string, user_id: int, game_id: int}
     */
    public function setup(): array
    {
        return $this->with(function (GameContext $c) {
            $options = array_values(array_filter(array_map('floatval', $c->betOptions()), fn (float $v) => $v > 0));
            sort($options);
            if ($options === []) {
                $options = [0.1, 0.5, 1.0, 5.0, 10.0];
            }

            return [
                'currency' => $c->currency->value, 'rtp' => $c->rtpTarget(), 'options' => $options,
                'min' => $options[0], 'max' => $options[count($options) - 1],
                'default' => $options[min(1, count($options) - 1)],
                'max_win' => $c->maxWin($options[count($options) - 1]),
                'user' => (string) ($c->user->username ?: 'Player'), 'user_id' => (int) $c->user->id, 'game_id' => (int) $c->game->id,
            ];
        }, false) ?? ['currency' => 'EUR', 'rtp' => 96.0, 'options' => [0.1, 1.0], 'min' => 0.1, 'max' => 1.0, 'default' => 1.0,
            'max_win' => 1000.0, 'user' => 'Player', 'user_id' => 0, 'game_id' => 0];
    }

    /** The shop's return target, %. */
    public function rtp(): float
    {
        return $this->with(fn (GameContext $c) => $c->rtpTarget(), false) ?? 90.0;
    }

    /**
     * The highest multiplier stakes totalling `$total` may reach: the shop's
     * max-win rule (× the stake) and what the bank can pay out.
     */
    public function cap(float $total): float
    {
        return $this->with(function (GameContext $c) use ($total) {
            $cap = $c->maxWinMultiplier();
            if ($total > 0 && ! $c->demo) {
                $cap = min($cap, $c->bankAvailable() / $total);
            }

            return max(1.0, $cap);
        }, false) ?? 1.0;
    }

    /**
     * Take the stakes of a round about to fly, in order, while the balance
     * covers them.
     *
     * @param  list<float>  $stakes
     * @return list<bool> taken, per stake
     */
    public function commit(array $stakes, int $round, string $game): array
    {
        return $this->with(function (GameContext $c) use ($stakes, $round, $game) {
            $taken = [];
            foreach ($stakes as $stake) {
                if ($stake <= 0 || $stake > $c->balance() + 1e-9) {
                    $taken[] = false;

                    continue;
                }
                $c->placeBet($stake);
                $c->recordRound(new SpinResult($stake, 0.0, [], [], 'bet', ['crash' => $game, 'round' => $round]),
                    (string) json_encode(['round' => $round, 'stake' => $stake]));
                $taken[] = true;
            }

            return $taken;
        }) ?? array_fill(0, count($stakes), false);
    }

    /** Pay a cash-out; returns what was credited. */
    public function pay(float $stake, float $multiplier, int $round, string $game): float
    {
        $win = floor($stake * $multiplier * 100 + 1e-7) / 100;

        return $this->with(function (GameContext $c) use ($win, $stake, $multiplier, $round, $game) {
            $paid = $c->awardWin($win);
            $c->recordRound(new SpinResult(0.0, $paid, [], [], 'cashout', ['crash' => $game, 'round' => $round, 'x' => $multiplier]),
                (string) json_encode(['round' => $round, 'stake' => $stake, 'x' => $multiplier, 'win' => $paid]));

            return $paid;
        }) ?? 0.0;
    }

    /**
     * @template T
     *
     * @param  callable(GameContext): T  $fn
     * @return T|null
     */
    private function with(callable $fn, bool $write = true): mixed
    {
        try {
            $session = $this->load(true);
            if ($session === null) {
                return null;
            }
            $run = function () use ($session, $fn) {
                $session->user->unsetRelation('wallet');

                return $fn(new GameContext($session->user, $session->game, app(Ledger::class), app(Banker::class)));
            };
            $result = $write ? DB::transaction($run) : $run();
            if ($write) {
                $session->forceFill(['last_seen_at' => now()])->saveQuietly();
            }

            return $result;
        } catch (Throwable $e) {
            report($e);
            try {
                DB::reconnect();
            } catch (Throwable) {
            }

            return null;
        }
    }

    private function load(bool $fresh = false): ?GameSession
    {
        if ($this->session === null || $fresh) {
            $this->session = self::find($this->token);
        }

        return $this->session;
    }
}
