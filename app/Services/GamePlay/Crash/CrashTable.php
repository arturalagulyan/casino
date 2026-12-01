<?php

namespace App\Services\GamePlay\Crash;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * One player's crash game on one socket: rounds back to back —
 *
 *   betting  (timings->betting ms)  bets for this round are taken in
 *   flying   the multiplier climbs ({@see CrashMath::at()}) until the crash
 *            point drawn at take-off; cash-outs pay stake × the multiplier
 *   crashed  (timings->pause ms)    open stakes lost; then the next round
 *
 * The crash point is drawn when the round takes off, from the shop's RTP and
 * capped so the stakes in play stay within the bank and the max-win rule
 * ({@see CrashWallet::cap()}). Nothing about it leaves the server before the
 * crash. A cash-out is valued by the server's clock (never above what the
 * client last showed, when it says), and refused once the crash time passed.
 *
 * A bet placed while a round flies is for the next one. Stakes are taken at
 * take-off ({@see CrashWallet::commit()}); a player who leaves mid-flight has
 * auto cash-outs below the crash point paid, the rest lost.
 *
 * Round numbers and the last crash points (the history strip every client
 * shows) survive reloads, per player and game.
 */
class CrashTable
{
    public const string BETTING = 'betting';

    public const string FLYING = 'flying';

    public const string CRASHED = 'crashed';

    public string $phase = self::CRASHED;

    public int $round = 0;

    /** when the current phase began (scheduler ms) */
    public float $phaseAt = 0.0;

    /** this round's crash point — server side only */
    private float $crashX = 1.0;

    private float $crashMs = 0.0;

    /** @var array<int, CrashBet> by id */
    public array $bets = [];

    private int $nextBetId = 1;

    /** @var list<int> timer handles */
    private array $timers = [];

    private ?int $ticker = null;

    private bool $closed = false;

    /** @var array<string, mixed> wire state (handshake done, ids, …) */
    public array $wireState = [];

    private ?array $setup = null;

    /** @param Closure(string): void $send */
    public function __construct(
        public readonly CrashWallet $wallet,
        public readonly CrashWire $wire,
        public readonly Scheduler $clock,
        private readonly Closure $send,
        public readonly string $game,
    ) {}

    // ---- lifecycle ------------------------------------------------------

    public function start(): void
    {
        $this->round = (int) (Cache::get($this->key('round')) ?? 0);
        $this->wire->open($this);
        $this->timers[] = $this->clock->every($this->wire->timings()->heartbeat, fn () => $this->wire->heartbeat($this));
        $this->openBetting();
    }

    public function message(string $frame): void
    {
        if (! $this->closed) {
            $this->wire->message($this, $frame);
        }
    }

    /** The socket closed: stop, settle what flies. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        foreach ($this->timers as $id) {
            $this->clock->cancel($id);
        }
        if ($this->ticker !== null) {
            $this->clock->cancel($this->ticker);
        }
        if ($this->phase === self::FLYING) {
            foreach ($this->bets as $bet) {
                if ($bet->status === CrashBet::ACTIVE && $bet->round === $this->round) {
                    if ($bet->auto !== null && $bet->auto < $this->crashX) {
                        $this->pay($bet, $bet->auto);
                    } else {
                        $bet->status = CrashBet::LOST;
                    }
                }
            }
            $this->remember($this->crashX);
            $this->settled();
        }
    }

    public function send(string $frame): void
    {
        if (! $this->closed) {
            ($this->send)($frame);
        }
    }

    // ---- what wires read --------------------------------------------------

    /** @return array{currency: string, rtp: float, options: list<float>, min: float, max: float, default: float, max_win: float, user: string, user_id: int, game_id: int} */
    public function setup(): array
    {
        return $this->setup ??= $this->wallet->setup();
    }

    /** The balance shown: the wallet less the stakes placed but not taken yet. */
    public function balance(): float
    {
        $pending = 0.0;
        foreach ($this->bets as $bet) {
            if ($bet->status === CrashBet::PENDING) {
                $pending += $bet->stake;
            }
        }

        return round($this->wallet->balance() - $pending, 2);
    }

    /** ms since the current phase began */
    public function elapsed(): float
    {
        return max(0.0, $this->clock->now() - $this->phaseAt);
    }

    /** ms the betting phase has left (0 outside it) */
    public function bettingLeft(): float
    {
        return $this->phase === self::BETTING ? max(0.0, $this->wire->timings()->betting - $this->elapsed()) : 0.0;
    }

    /** The multiplier now: 1 before take-off, the crash point after. */
    public function multiplier(): float
    {
        return match ($this->phase) {
            self::FLYING => min(CrashMath::at($this->elapsed()), $this->crashX),
            self::CRASHED => $this->round > 0 ? $this->lastX() : 1.0,
            default => 1.0,
        };
    }

    /** @return list<array{round: int, x: float}> latest first */
    public function history(int $n = 30): array
    {
        return array_slice((array) (Cache::get($this->key('history')) ?? []), 0, $n);
    }

    /** @return list<CrashBet> this round's (or, flying, also the next round's) open bets */
    public function openBets(): array
    {
        return array_values(array_filter($this->bets, fn (CrashBet $b) => $b->open()));
    }

    public function bet(int $id): ?CrashBet
    {
        return $this->bets[$id] ?? null;
    }

    /** The open bet in a slot, preferring the round in play. */
    public function betInSlot(int $slot): ?CrashBet
    {
        $found = null;
        foreach ($this->bets as $bet) {
            if ($bet->slot === $slot && $bet->open()) {
                if ($bet->round === $this->round) {
                    return $bet;
                }
                $found ??= $bet;
            }
        }

        return $found;
    }

    // ---- what wires do -----------------------------------------------------

    /**
     * Place a stake in a bet slot: for this round while it takes bets, else
     * for the next. Returns the bet, or an error code (`limits`, `funds`, `busy`).
     *
     * @param  array<string, mixed>  $meta
     */
    public function placeBet(int $slot, float $stake, ?float $auto = null, array $meta = []): CrashBet|string
    {
        $setup = $this->setup();
        $stake = round($stake, 2);
        if ($stake < $setup['min'] - 1e-9 || $stake > $setup['max'] + 1e-9) {
            return 'limits';
        }
        $round = $this->phase === self::BETTING ? $this->round : $this->round + 1;
        foreach ($this->bets as $bet) {
            if ($bet->slot === $slot && $bet->round === $round && $bet->open()) {
                return 'busy';
            }
        }
        if ($stake > $this->balance() + 1e-9) {
            return 'funds';
        }
        $auto = $auto !== null && $auto > 1.0 ? CrashMath::floor2($auto) : null;
        $bet = new CrashBet($this->nextBetId++, $slot, $stake, $round, $auto, $meta);
        $this->bets[$bet->id] = $bet;

        return $bet;
    }

    /** Withdraw a bet whose round hasn't taken off. */
    public function cancelBet(CrashBet $bet): bool
    {
        if ($bet->status !== CrashBet::PENDING) {
            return false;
        }
        $bet->status = CrashBet::CANCELLED;

        return true;
    }

    /**
     * Cash a flying bet out now. `$shown` is the multiplier the client
     * displayed when the player pressed (paid if lower than the server's).
     * Returns the bet or an error code (`state`, `late`).
     */
    public function cashOut(CrashBet $bet, ?float $shown = null): CrashBet|string
    {
        if ($this->phase !== self::FLYING || $bet->status !== CrashBet::ACTIVE || $bet->round !== $this->round) {
            return 'state';
        }
        $ms = $this->elapsed();
        if ($ms >= $this->crashMs) {
            $this->crash();

            return 'late';
        }
        $x = min(CrashMath::at($ms), $this->crashX);
        if ($shown !== null && $shown >= 1.0 && $shown < $x) {
            $x = CrashMath::floor2($shown);
        }
        $this->pay($bet, $x);

        return $bet;
    }

    // ---- the round loop ------------------------------------------------------

    private function openBetting(): void
    {
        if ($this->closed) {
            return;
        }
        $this->round++;
        Cache::forever($this->key('round'), $this->round);
        $this->phase = self::BETTING;
        $this->phaseAt = $this->clock->now();
        // stakes of an earlier round that never flew (none should) are dropped
        foreach ($this->bets as $id => $bet) {
            if (! $bet->open() || $bet->round < $this->round) {
                unset($this->bets[$id]);
            }
        }
        $this->wire->betting($this);
        $this->timers[] = $this->clock->after($this->wire->timings()->betting, fn () => $this->takeoff());
    }

    private function takeoff(): void
    {
        if ($this->closed) {
            return;
        }
        $bets = array_values(array_filter($this->bets, fn (CrashBet $b) => $b->round === $this->round && $b->status === CrashBet::PENDING));
        if ($bets !== []) {
            $taken = $this->wallet->commit(array_map(fn (CrashBet $b) => $b->stake, $bets), $this->round, $this->game);
            foreach ($bets as $i => $bet) {
                $bet->status = ($taken[$i] ?? false) ? CrashBet::ACTIVE : CrashBet::REJECTED;
            }
        }
        $total = array_sum(array_map(fn (CrashBet $b) => $b->status === CrashBet::ACTIVE ? $b->stake : 0.0, $bets));
        $this->crashX = CrashMath::draw($this->wallet->rtp(), $total > 0 ? $this->wallet->cap($total) : CrashMath::CEILING);
        $this->crashMs = CrashMath::msFor($this->crashX);
        $this->phase = self::FLYING;
        $this->phaseAt = $this->clock->now();
        $this->wire->takeoff($this, $bets);
        $this->ticker = $this->clock->every($this->wire->timings()->tick, fn () => $this->tick());
    }

    private function tick(): void
    {
        if ($this->phase !== self::FLYING) {
            return;
        }
        $ms = $this->elapsed();
        if ($ms >= $this->crashMs) {
            $this->crash();

            return;
        }
        $x = CrashMath::at($ms);
        foreach ($this->bets as $bet) {
            if ($bet->status === CrashBet::ACTIVE && $bet->round === $this->round && $bet->auto !== null && $bet->auto <= $x) {
                $this->pay($bet, $bet->auto);
                $this->wire->autoCashedOut($this, $bet);
            }
        }
        $this->wire->tick($this, $x);
    }

    private function crash(): void
    {
        if ($this->phase !== self::FLYING) {
            return;
        }
        if ($this->ticker !== null) {
            $this->clock->cancel($this->ticker);
            $this->ticker = null;
        }
        $this->phase = self::CRASHED;
        $this->phaseAt = $this->clock->now();
        foreach ($this->bets as $bet) {
            if ($bet->status === CrashBet::ACTIVE && $bet->round === $this->round) {
                $bet->status = CrashBet::LOST;
            }
        }
        $this->remember($this->crashX);
        $this->settled();
        $this->wire->crashed($this, $this->crashX);
        $this->timers[] = $this->clock->after($this->wire->timings()->pause, fn () => $this->openBetting());
    }

    private function pay(CrashBet $bet, float $x): void
    {
        $bet->status = CrashBet::CASHED;
        $bet->x = $x;
        $bet->win = $this->wallet->pay($bet->stake, $x, $this->round, $this->game);
    }

    private function remember(float $x): void
    {
        $history = $this->history(50);
        array_unshift($history, ['round' => $this->round, 'x' => $x]);
        Cache::forever($this->key('history'), array_slice($history, 0, 50));
    }

    /**
     * The player's settled bets, oldest first (the "My Bets" lists).
     *
     * @return list<array{round: int, slot: int, stake: float, x: float, win: float, crash: float, at: string}>
     */
    public function myBets(int $n = 24): array
    {
        return array_slice((array) (Cache::get($this->key('bets')) ?? []), -$n);
    }

    /** This round's taken bets into the player's bet history. */
    private function settled(): void
    {
        $rows = [];
        foreach ($this->bets as $bet) {
            if ($bet->round === $this->round && in_array($bet->status, [CrashBet::CASHED, CrashBet::LOST], true)) {
                $rows[] = ['round' => $this->round, 'slot' => $bet->slot, 'stake' => $bet->stake, 'x' => $bet->x,
                    'win' => $bet->win, 'crash' => $this->crashX, 'at' => now()->toIso8601ZuluString('millisecond')];
            }
        }
        if ($rows !== []) {
            Cache::forever($this->key('bets'), array_slice(array_merge($this->myBets(50), $rows), -50));
        }
    }

    private function lastX(): float
    {
        return (float) ($this->history(1)[0]['x'] ?? 1.0);
    }

    private function key(string $what): string
    {
        $setup = $this->setup();

        return "crash:{$what}:{$setup['user_id']}:{$setup['game_id']}";
    }
}
