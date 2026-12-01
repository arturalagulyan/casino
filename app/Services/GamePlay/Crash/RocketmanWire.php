<?php

namespace App\Services\GamePlay\Crash;

/**
 * Elbet's Rocketman client as Betboy serves it: Socket.IO (Engine.IO v4 text
 * frames: `0{…}` open, `40` connect, `42[event, data]`, server ping `2` / pong `3`).
 *
 *   login                 → login: player data, limits, multiplier history
 *   placed_bet            → bet_ack (stake held, balance shown less it), tick_bets
 *   canceled_bet          → bet_cancel_ack
 *   cashout {mp, ticket}  → cashout_ack (the client's own auto cash-out comes this way too)
 *   get_user_balance      → user_balance
 *
 * pushed every tick: game_state {rnd, mp, end, rs} — rs 0 taking bets, 1 flying; end at the crash.
 */
final class RocketmanWire implements CrashWire
{
    public function timings(): CrashTimings
    {
        return new CrashTimings(betting: 5000, pause: 5000, tick: 100, heartbeat: 25000);
    }

    public function binary(): bool
    {
        return false;
    }

    public function open(CrashTable $table): void
    {
        $table->wireState['sid'] = substr(base64_encode(random_bytes(15)), 0, 20);
        $table->send('0'.json_encode(['sid' => $table->wireState['sid'], 'upgrades' => [], 'pingTimeout' => 20000, 'pingInterval' => 25000]));
    }

    public function message(CrashTable $table, string $frame): void
    {
        if ($frame === '3' || $frame === '2') {
            if ($frame === '2') {
                $table->send('3');
            }

            return;
        }
        if (str_starts_with($frame, '40')) {
            $table->send('40'.json_encode(['sid' => substr(md5($table->wallet->token), 0, 20)]));

            return;
        }
        if (! str_starts_with($frame, '42')) {
            return;
        }
        $msg = json_decode(substr($frame, 2), true);
        if (! is_array($msg) || ! isset($msg[0])) {
            return;
        }
        $data = is_array($msg[1] ?? null) ? $msg[1] : [];
        match ((string) $msg[0]) {
            'login' => $this->login($table),
            'placed_bet' => $this->bet($table, $data),
            'canceled_bet' => $this->cancel($table, $data),
            'cashout' => $this->cashOut($table, $data),
            'get_user_balance' => $this->emit($table, 'user_balance', $this->balanceData($table)),
            'jackpot_data' => $this->emit($table, 'jackpot_data', (object) []),
            'get_tournament_info' => $table->send('42["tournament_info"]'),
            default => null,
        };
    }

    public function betting(CrashTable $table): void
    {
        $this->state($table);
    }

    public function takeoff(CrashTable $table, array $bets): void
    {
        foreach ($bets as $bet) {
            if ($bet->status === CrashBet::REJECTED && isset($table->wireState['in'])) {
                $this->emit($table, 'bet_cancel_ack', ['bet_cancel_ack' => ['ticket_id' => $bet->id, 'balance' => $table->balance()]]);
            }
        }
        $this->state($table);
    }

    public function tick(CrashTable $table, float $multiplier): void
    {
        $this->state($table, $multiplier);
    }

    public function autoCashedOut(CrashTable $table, CrashBet $bet): void
    {
        $this->emit($table, 'cashout_ack', ['cashout_ack' => ['win' => $bet->win, 'ticket_id' => $bet->id, 'win_eur' => $bet->win]]);
    }

    public function crashed(CrashTable $table, float $x): void
    {
        $this->state($table, $x, true);
        $table->wireState['ended'] = true;
    }

    public function heartbeat(CrashTable $table): void
    {
        $table->send('2');
    }

    // ---- requests ------------------------------------------------------------

    private function login(CrashTable $table): void
    {
        $s = $table->setup();
        $table->wireState['in'] = true;
        $history = array_map(fn (array $h) => [(string) $h['round'] => (float) $h['x']], $table->history(50));
        $open = [];
        foreach ($table->openBets() as $bet) {
            $open[] = $this->ticket($table, $bet);
        }
        $this->emit($table, 'login', [
            'sid' => $table->wireState['sid'], 'srv_sig' => '', 'isolated' => false, 'isolated_list' => '',
            'customization' => json_encode(['fastBallsAutoPlay' => false, 'fastBallsPaytablePopup' => true, 'fastBallsSessionPopup' => 30, 'rocketmanSessionPopup' => 30, 'usernamePopup' => false]),
            'free_tickets_count' => 0, 'free_tickets_money' => 0, 'open_tickets' => $open, 'existing_current_and_next_round_tickets' => (object) [],
            'multiplier_history' => $history, 'player_ticket_history' => [], 'launcher_params' => null, 'CurrencyNumberOfDigits' => 2,
            'rocketman_rtp' => $s['rtp'], 'psrt' => 0.005,
            'player_data' => [
                'id' => $s['user_id'].':'.$s['user'], 'meteor_shower_active' => false, 'meteor_shower_max_amount_per_player' => 0, 'meteor_shower_max_players' => 0,
                'new_player' => 0, 'currency_code' => $s['currency'], 'currency_exchange_rate' => 1, 'country_code' => '', 'company' => 'Elbet',
                'username' => $s['user'], 'userDefinedName' => '', 'first_name' => '', 'last_name' => '', 'language_id' => 40,
                'balance' => $table->balance(), 'promobalance' => 0, 'current_free_tickets_count' => 0, 'current_free_tickets_money' => 0,
                'promo_win_to_bonus' => 0, 'bonus_promo_money' => 0, 'bonus_promo_currency_code' => 'None', 'bonus_free_tickets_money' => 0,
                'bonus_free_tickets_currency_code' => 'None', 'avatar_id' => 0, 'sound_enabled' => 1, 'music_enabled' => 1, 'platform_id' => 1, 'is_vip' => 0,
                'company_currency_data' => ['min_bet' => $s['min'], 'max_bet' => $s['max'], 'default_bet' => $s['default'],
                    'max_win' => $s['max_win'], 'prefined_bets' => $s['options']],
            ],
        ]);
        $this->state($table);
    }

    private function bet(CrashTable $table, array $data): void
    {
        $slot = (int) ($data['bet_button_id'] ?? 1);
        $bet = $table->placeBet($slot, (float) ($data['bet_amount'] ?? 0), null, ['ticket_type' => '1']);
        if (is_string($bet)) {
            $this->emit($table, 'bet_ack', ['bet_ack' => ['bet' => (float) ($data['bet_amount'] ?? 0), 'bet_passed' => false, 'bet_button_id' => $slot,
                'balance' => $table->balance(), 'promobalance' => 0, 'msg' => $bet === 'funds' ? 'Insufficient funds' : 'Bet not accepted']]);
            $this->emit($table, 'exception', ['desc' => $bet === 'funds' ? 'Insufficient funds' : 'Bet not accepted']);

            return;
        }
        $this->emit($table, 'bet_ack', ['bet_ack' => ['bet' => $bet->stake, 'bet_passed' => true, 'bet_button_id' => $slot, 'ticket_id' => $bet->id,
            'ticket_type' => '1', 'round_id' => $bet->round, 'bet_eur' => $bet->stake, 'balance' => $table->balance(), 'promobalance' => 0,
            'free_tickets_count' => 0, 'free_tickets_money' => 0, 'current_free_tickets_count' => 0, 'current_free_tickets_money' => 0,
            'insurance_enabled' => null, 'min_cashout_multiplier' => 0]]);
        $s = $table->setup();
        $this->emit($table, 'tick_bets', [(string) $bet->id => ['username' => $this->masked($s['user']), 'company_name' => '', 'bet' => $bet->stake,
            'bet_eur' => $bet->stake, 'round_id' => $bet->round, 'avatar_id' => 0, 'country_code' => '', 'currency_code' => $s['currency']]]);
    }

    private function cancel(CrashTable $table, array $data): void
    {
        $bet = $table->bet((int) ($data['ticket_id'] ?? 0));
        if ($bet === null || ! $table->cancelBet($bet)) {
            $this->emit($table, 'exception', ['desc' => 'Bet can not be cancelled']);

            return;
        }
        $this->emit($table, 'bet_cancel_ack', ['bet_cancel_ack' => ['ticket_id' => $bet->id, 'balance' => $table->balance()]]);
        $this->emit($table, 'tick_canceled_bets', [(string) $bet->id => true]);
    }

    private function cashOut(CrashTable $table, array $data): void
    {
        $bet = $table->bet((int) ($data['ticket_id'] ?? 0));
        $shown = isset($data['mp']) && is_numeric($data['mp']) ? (float) $data['mp'] : null;
        $done = $bet ? $table->cashOut($bet, $shown) : 'state';
        if (is_string($done)) {
            if ($done !== 'late') {
                $this->emit($table, 'exception', ['desc' => 'Cashout not possible']);
            }

            return;
        }
        $this->autoCashedOut($table, $done);
        $this->emit($table, 'tick_cashouts', [(string) $done->id => ['win_eur' => $done->win, 'win_in_player_currency' => $done->win]]);
    }

    // ---- frames ---------------------------------------------------------------

    private function state(CrashTable $table, ?float $mp = null, bool $end = false): void
    {
        if (! isset($table->wireState['in'])) {
            return;
        }
        $flying = $table->phase !== CrashTable::BETTING;
        $mp ??= $table->multiplier();
        $table->send('42'.json_encode(['game_state', ['rnd' => $table->round, 'mp' => $mp,
            'end' => $end || $table->phase === CrashTable::CRASHED, 'rs' => $flying ? 1 : 0]]));
    }

    private function emit(CrashTable $table, string $event, mixed $data): void
    {
        $table->send('42'.json_encode([$event, $data]));
    }

    /** @return array<string, mixed> */
    private function balanceData(CrashTable $table): array
    {
        return ['balance' => $table->balance(), 'promobalance' => 0, 'free_tickets_count' => 0, 'free_tickets_money' => 0,
            'current_free_tickets_count' => 0, 'current_free_tickets_money' => 0, 'bonus_promo_money' => 0,
            'bonus_promo_currency_code' => 'None', 'bonus_free_tickets_money' => 0, 'bonus_free_tickets_currency_code' => 'None',
            'currency_code' => $table->setup()['currency']];
    }

    /** @return array<string, mixed> */
    private function ticket(CrashTable $table, CrashBet $bet): array
    {
        return ['ticket_id' => $bet->id, 'ticket_type' => '1', 'round_id' => $bet->round, 'bet' => $bet->stake,
            'buttonIndex' => $bet->slot - 1, 'bet_button_id' => $bet->slot, 'min_cashout_multiplier' => 0, 'insurance_enabled' => 0];
    }

    private function masked(string $u): string
    {
        return mb_strlen($u) > 2 ? mb_substr($u, 0, 2).'***'.mb_substr($u, -1) : $u;
    }
}
