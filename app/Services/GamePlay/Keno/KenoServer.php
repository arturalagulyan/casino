<?php

namespace App\Services\GamePlay\Keno;

use App\Models\Game;
use App\Models\KenoDraw;
use App\Models\KenoTicket;
use App\Models\User;
use App\Services\Banker;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\SpinResult;
use App\Services\Ledger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Keno Austria's draws — one for every player of every shop, as the client
 * expects (its clock: a draw every 180 s, the 20 balls shown 3 s apart).
 *
 *   round R     is drawn at R × 180 s (Unix time); a ticket placed before then,
 *               up to CLOSE s before, plays on it
 *   the draw    made on first need once its time has come (a player's 903 poll,
 *               keno:settle every minute): 20 of 80 by CSPRNG — redrawn only when
 *               it would pay more than a shop's bank can, the cheapest kept if
 *               none fits; each ticket's hits and payout (the paytable, capped at
 *               its shop's max win) stored with it
 *   settlement  SETTLE_AFTER s after the draw (the client has shown the balls by
 *               then): payouts credited (awardWin, a round of their own), tickets
 *               WON / LOST
 *
 * Stakes are taken when a ticket is placed (placeBet, recorded as a bet round).
 */
class KenoServer
{
    public const int CYCLE = 180;

    /** No more bets in the last seconds before a draw */
    public const int CLOSE = 5;

    /** Tickets settle this long after their draw: when the client has shown all 20 balls */
    public const int SETTLE_AFTER = 58;

    private const int REDRAWS = 100;

    /** @var array<string, GameContext> by "user:game", for one settlement run */
    private array $contexts = [];

    public function __construct(private readonly Ledger $ledger, private readonly Banker $banker) {}

    public static function now(): int
    {
        return now()->getTimestamp();
    }

    /** The round drawn last (its draw time has passed) */
    public static function lastRound(?int $now = null): int
    {
        return intdiv($now ?? self::now(), self::CYCLE);
    }

    /** Seconds until the next draw */
    public static function secondsLeft(?int $now = null): int
    {
        $now ??= self::now();

        return (self::lastRound($now) + 1) * self::CYCLE - $now;
    }

    /** Round `$round`'s draw — made now if its time has come and nobody has yet; null before then */
    public function draw(int $round): ?KenoDraw
    {
        if ($round * self::CYCLE > self::now()) {
            return null;
        }
        $draw = KenoDraw::find($round);
        if (! $draw) {
            try {
                KenoDraw::query()->insert(['round' => $round, 'numbers' => json_encode($this->choose($round)), 'drawn_at' => now()]);
            } catch (UniqueConstraintViolationException) {
                // drawn meanwhile by another request: theirs stands
            }
            $draw = KenoDraw::findOrFail($round);
        }
        $this->score($draw);

        return $draw;
    }

    /**
     * Place a ticket on the next draw: '0' placed, else the client's error code
     * (-1 stake outside the limits or bad numbers, -2 balance short, -3 no more bets).
     *
     * @param  list<int>  $picks
     * @return array{0: string, 1: KenoTicket|null}
     */
    public function place(GameContext $context, float $stake, array $picks, float $min, float $max): array
    {
        $now = self::now();
        $round = self::lastRound($now) + 1;
        if ($round * self::CYCLE - $now <= self::CLOSE) {
            return ['-3', null];
        }
        if ($picks === [] || $stake < $min - 1e-9 || $stake > $max + 1e-9 || abs($stake * 100 - round($stake * 100)) > 1e-6) {
            return ['-1', null];
        }
        if ($stake > $context->balance() + 1e-9) {
            return ['-2', null];
        }
        $context->placeBet($stake);
        $ticket = KenoTicket::create([
            'user_id' => $context->user->id, 'game_id' => $context->game->id, 'shop_id' => $context->game->shop_id,
            'round' => $round, 'numbers' => $picks, 'stake' => $stake, 'status' => KenoTicket::OPEN,
        ]);
        $context->recordRound(new SpinResult($stake, 0.0, [], [], 'bet', ['keno' => $round, 'ticket' => $ticket->id, 'numbers' => $picks]),
            (string) json_encode(['round' => $round, 'ticket' => $ticket->id, 'numbers' => $picks, 'stake' => $stake]));

        return ['0', $ticket];
    }

    /**
     * Settle every ticket whose draw is SETTLE_AFTER s past, and make the last
     * draw if nobody has. Returns the number of tickets settled.
     */
    public function settleDue(): int
    {
        $now = self::now();
        $this->draw(self::lastRound($now));
        $due = intdiv($now - self::SETTLE_AFTER, self::CYCLE);
        $rounds = KenoTicket::query()->where('status', KenoTicket::OPEN)->where('round', '<=', $due)
            ->distinct()->orderBy('round')->pluck('round');
        $settled = 0;
        foreach ($rounds as $round) {
            $this->draw((int) $round);
            $ids = KenoTicket::query()->where('round', $round)->where('status', KenoTicket::OPEN)->pluck('id');
            foreach ($ids as $id) {
                $settled += $this->settle((int) $id) ? 1 : 0;
            }
        }
        $this->contexts = [];

        return $settled;
    }

    /** Pay one ticket (once): its payout credited, WON / LOST */
    private function settle(int $id): bool
    {
        return DB::transaction(function () use ($id) {
            $ticket = KenoTicket::query()->whereKey($id)->lockForUpdate()->first();
            if (! $ticket || $ticket->status !== KenoTicket::OPEN || $ticket->hits === null) {
                return false;
            }
            $context = $this->context($ticket, fresh: true);   // its own transaction: the wallet as it is now
            $paid = 0.0;
            if ($context && (float) $ticket->payout > 0) {
                $paid = $context->awardWin((float) $ticket->payout);
                $context->recordRound(new SpinResult(0.0, $paid, [], [], 'keno',
                    ['keno' => $ticket->round, 'ticket' => $ticket->id, 'hits' => $ticket->hits]),
                    (string) json_encode(['round' => $ticket->round, 'ticket' => $ticket->id, 'numbers' => $ticket->numbers,
                        'hits' => $ticket->hits, 'stake' => (float) $ticket->stake, 'win' => $paid]));
            }
            $ticket->update(['status' => $paid > 0 ? KenoTicket::WON : KenoTicket::LOST, 'payout' => $paid, 'settled_at' => now()]);

            return true;
        });
    }

    /** Hits and payouts of a draw's tickets not scored yet */
    private function score(KenoDraw $draw): void
    {
        $tickets = KenoTicket::query()->where('round', $draw->round)->whereNull('hits')->get();
        foreach ($tickets as $ticket) {
            $hits = KenoMath::hits($ticket->numbers, $draw->numbers);
            KenoTicket::query()->whereKey($ticket->id)->whereNull('hits')
                ->update(['hits' => $hits, 'payout' => $this->payout($ticket, $hits)]);
        }
    }

    /** A ticket's payout for `$hits`: the paytable, capped at its shop's max win */
    private function payout(KenoTicket $ticket, int $hits): float
    {
        $win = KenoMath::payout((float) $ticket->stake, count($ticket->numbers), $hits);
        $context = $win > 0 ? $this->context($ticket) : null;

        return $context ? min($win, $context->maxWin((float) $ticket->stake)) : $win;
    }

    /**
     * The numbers of round `$round`: a fair draw, unless it would pay some shop
     * more than its bank holds — then another, up to REDRAWS, the one owing the
     * least kept.
     *
     * @return list<int>
     */
    private function choose(int $round): array
    {
        $tickets = KenoTicket::query()->where('round', $round)->where('status', KenoTicket::OPEN)->get();
        $best = null;
        $bestOver = INF;
        for ($i = 0; $i < self::REDRAWS; $i++) {
            $numbers = KenoMath::draw();
            if ($tickets->isEmpty()) {
                return $numbers;
            }
            $owed = [];
            $available = [];
            foreach ($tickets as $ticket) {
                $hits = KenoMath::hits($ticket->numbers, $numbers);
                $win = KenoMath::payout((float) $ticket->stake, count($ticket->numbers), $hits);
                $context = $win > 0 ? $this->context($ticket) : null;
                if (! $context || $context->demo) {
                    continue;
                }
                $bank = $context->settlementBank();
                $key = $bank::class.':'.$bank->getKey();
                $owed[$key] = ($owed[$key] ?? 0) + min($win, $context->maxWin((float) $ticket->stake));
                $available[$key] ??= $context->bankAvailable();
            }
            $over = 0.0;
            foreach ($owed as $key => $sum) {
                $over += max(0.0, $sum - $available[$key]);
            }
            if ($over <= 1e-9) {
                return $numbers;
            }
            if ($over < $bestOver) {
                [$best, $bestOver] = [$numbers, $over];
            }
        }

        return $best ?? KenoMath::draw();
    }

    private function context(KenoTicket $ticket, bool $fresh = false): ?GameContext
    {
        $key = $ticket->user_id.':'.$ticket->game_id;
        if ($fresh || ! isset($this->contexts[$key])) {
            $user = User::query()->with('wallet')->find($ticket->user_id);
            $game = Game::query()->with(['template', 'shop'])->find($ticket->game_id);
            if (! $user || ! $game) {
                return null;
            }
            $this->contexts[$key] = new GameContext($user, $game, $this->ledger, $this->banker);
        }

        return $this->contexts[$key];
    }
}
