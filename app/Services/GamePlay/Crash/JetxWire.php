<?php

namespace App\Services\GamePlay\Crash;

use Illuminate\Support\Str;

/**
 * SmartSoft's JetX client as Betboy serves it: an ASP.NET SignalR 2 hub `h`
 * over a WebSocket (negotiate/start answered over HTTP by CrashController).
 *
 * invocations {"H":"h","M":<method>,"A":[token, …],"I":n} → {"I":"n","R":…}:
 *   CreateLoadTimeGameInfo   limits
 *   GetBoardInfo             the round's state, history, the player's bets
 *   GetPlayerInfo / Post     the player's balance and bet buttons
 *   PostBet {Amount, Autocashout, Position}   (only while the round takes bets)
 *   Cashout {Position}
 *   TimerPing                online players
 *
 * pushed {"C":id,"M":[{"H":"h","M":…,"A":[…]}]}: gBoard (a round opens for
 * bets), response {f crashed, v multiplier, s seconds, h hash} every tick,
 * g (a bet `b` / cash-out `c` in the players list). Keep-alive `{}`.
 */
final class JetxWire implements CrashWire
{
    /** the client's ExchangeRate (its players list shows amounts ÷ this) */
    private const int RATE = 10000000;

    public function timings(): CrashTimings
    {
        return new CrashTimings(betting: 7000, pause: 2000, tick: 100, heartbeat: 10000);
    }

    public function binary(): bool
    {
        return false;
    }

    public function open(CrashTable $table): void
    {
        $table->wireState['counter'] = (string) Str::uuid();
        $table->wireState['msg'] = 1;
        $table->wireState['hash'] = strtoupper(hash('sha256', random_bytes(16)));
        $table->send((string) json_encode(['C' => 'd-'.$this->msgId($table), 'S' => 1, 'M' => []]));
    }

    public function message(CrashTable $table, string $frame): void
    {
        $call = json_decode($frame, true);
        if (! is_array($call) || ! isset($call['M'], $call['I'])) {
            return;
        }
        $id = (string) $call['I'];
        $args = (array) ($call['A'] ?? []);
        $arg = is_array($args[1] ?? null) ? $args[1] : [];
        $result = match ((string) $call['M']) {
            'CreateLoadTimeGameInfo' => $this->limits($table),
            'GetBoardInfo' => $this->board($table),
            'GetPlayerInfo', 'Post' => $this->player($table),
            'PostBet' => $this->bet($table, $arg),
            'Cashout' => $this->cashOut($table, $arg),
            'TimerPing' => ['o' => 1],
            default => null,
        };
        if ($result !== null) {
            $table->send((string) json_encode(['I' => $id, 'R' => $result]));
        }
    }

    public function betting(CrashTable $table): void
    {
        $table->wireState['hash'] = strtoupper(hash('sha256', random_bytes(16)));
        $this->push($table, 'gBoard', [null]);
    }

    public function takeoff(CrashTable $table, array $bets): void
    {
        $this->push($table, 'response', [['f' => false, 'v' => 1.0, 's' => 0, 'h' => $table->wireState['hash']]]);
    }

    public function tick(CrashTable $table, float $multiplier): void
    {
        $this->push($table, 'response', [['f' => false, 'v' => $multiplier, 's' => round($table->elapsed() / 1000, 2), 'h' => '']]);
    }

    public function autoCashedOut(CrashTable $table, CrashBet $bet): void
    {
        $this->players($table, 'c', $bet);
    }

    public function crashed(CrashTable $table, float $x): void
    {
        $this->push($table, 'response', [['f' => true, 'v' => $x, 's' => round(CrashMath::msFor($x) / 1000, 2), 'h' => '']]);
    }

    public function heartbeat(CrashTable $table): void
    {
        $table->send('{}');
    }

    // ---- invocations --------------------------------------------------------------

    /** @return array<string, mixed> */
    private function limits(CrashTable $table): array
    {
        $s = $table->setup();

        return ['MinMultiplier' => 0, 'MinBetAmount' => $s['min'], 'MaxBetAmount' => $s['max'], 'MaxWinAmount' => $s['max_win'],
            'IsPortalFilterOn' => false, 'ShowGameInfoOnStart' => false, 'ExchangeRate' => self::RATE, 'ConvertToPlayerCurrency' => true,
            'AutoCashOutMinValue' => 1.35, 'AutoCashOutMaxValue' => 10000, 'AutoBetOn' => true, 'TwoBetOn' => true, 'ShowRtp' => false,
            'StopGamblingUrl' => ''];
    }

    /** @return array<string, mixed> */
    private function board(CrashTable $table): array
    {
        $crashed = $table->phase === CrashTable::CRASHED;
        $socket = match ($table->phase) {
            CrashTable::FLYING => ['f' => false, 'v' => $table->multiplier(), 's' => round($table->elapsed() / 1000, 2), 'h' => ''],
            CrashTable::CRASHED => ['f' => true, 'v' => $table->multiplier(), 's' => round(CrashMath::msFor($table->multiplier()) / 1000, 2), 'h' => ''],
            default => ['f' => false, 'v' => 0, 's' => 0, 'h' => ''],
        };
        $spins = array_map(fn (array $h) => ['Coefficient' => (float) $h['x'], 'SpinHash' => strtoupper(hash('sha256', 'jetx'.$h['round'])),
            'Info' => $h['x'].'_'.strtoupper(hash('sha256', 'jetx'.$h['round'])), 'SpinTime' => now()->toIso8601ZuluString('millisecond')], $table->history(30));

        return ['SocketInfo' => $socket, 'PlayerInfo' => $this->player($table), 'IsFinnished' => $crashed,
            'Coefficient' => $crashed ? $table->multiplier() : null, 'MaxCashoutCoeff' => 20000,
            'Last24ClientSpins' => $this->clientSpins($table), 'Last100Spins' => $spins, 'ShowPlayerBets' => true,
            'TopDailyBigWins' => [], 'TopWeeklyBigWins' => [], 'TopMonthlyBigWins' => [], 'TopDailyHugeWins' => [], 'TopWeeklyHugeWins' => [],
            'TopMonthlyHugeWins' => [], 'TopDailyCoeffs' => [], 'TopWeeklyCoeffs' => [], 'TopMonthlyCoeffs' => [],
            'CurrentSpinHash' => $table->wireState['hash'] ?? '', 'CurrentDateTime' => now()->toIso8601ZuluString('millisecond'),
            'ClientChatKey' => null, 'BoardVersion' => 0, 'PlayerKey' => $table->wireState['counter'] ?? '', 'IsObserver' => false,
            'IsGameFinished' => $crashed, 'IsGameStarted' => $table->phase !== CrashTable::BETTING, 'Options' => []];
    }

    /** @return array<string, mixed> */
    private function bet(CrashTable $table, array $arg): array
    {
        $slot = (int) ($arg['Position'] ?? 0);
        $auto = isset($arg['Autocashout']) && is_numeric($arg['Autocashout']) ? (float) $arg['Autocashout'] : null;
        if ($table->phase !== CrashTable::BETTING || $slot < 0 || $slot > 1) {
            return ['ErrorMessage' => 'error.jetx.bet.not.accepted'];
        }
        $bet = $table->placeBet($slot, (float) ($arg['Amount'] ?? 0), $auto);
        if (is_string($bet)) {
            return ['ErrorMessage' => match ($bet) {
                'funds' => 'error.jetx.not.enough.money', 'limits' => 'error.jetx.bet.limit', default => 'error.jetx.bet.not.accepted',
            }];
        }
        $this->players($table, 'b', $bet);

        return $this->player($table);
    }

    /** @return array<string, mixed> */
    private function cashOut(CrashTable $table, array $arg): array
    {
        $bet = $table->betInSlot((int) ($arg['Position'] ?? 0));
        $done = $bet ? $table->cashOut($bet) : 'state';
        if (is_string($done)) {
            return ['ErrorMessage' => 'error.jetx.cashout'];
        }
        $this->players($table, 'c', $done);

        return $this->player($table, $done);
    }

    /**
     * The player's balance and four bet buttons (two bets, two gift spins).
     *
     * @return array<string, mixed>
     */
    private function player(CrashTable $table, ?CrashBet $justCashed = null): array
    {
        $s = $table->setup();
        $bets = [];
        for ($i = 0; $i < 4; $i++) {
            $row = ['ActiveButton' => 'placement', 'CashoutStep' => 0, 'WonAmount' => 0, 'IsActive' => $i === 0, 'BetAmount' => 0,
                'NextBetAmount' => 0, 'AutoCashout' => false, 'AutoCashoutValue' => 0, 'NextAutoCashout' => false, 'NextAutoCashoutValue' => 0];
            $bet = $justCashed?->slot === $i ? $justCashed : $table->betInSlot($i);
            if ($bet !== null && $bet->round === $table->round) {
                $row['IsActive'] = true;
                $row['BetAmount'] = $bet->stake;
                $row['AutoCashout'] = $bet->auto !== null;
                $row['AutoCashoutValue'] = $bet->auto ?? $bet->stake;
                $row['ActiveButton'] = match ($bet->status) {
                    CrashBet::PENDING => 'disable',
                    CrashBet::ACTIVE => 'cashout',
                    default => 'placement',
                };
                if ($bet->status === CrashBet::CASHED) {
                    $row['CashoutStep'] = $bet->x;
                    $row['WonAmount'] = $bet->win;
                }
            }
            $bets[] = $row;
        }

        return ['CounterId' => $table->wireState['counter'] ?? '', 'Bets' => $bets, 'AvailableAmount' => $table->balance(),
            'DisplayName' => $s['user'], 'PortalName' => 'casino', 'JackpotThrowAmount' => null, 'JackpotThrowAmountPerPlayer' => null,
            'GiftSpinCount' => 0, 'GiftSpinTotalWin' => 0, 'GiftSpinsStartAmount' => 0, 'GiftSpinAmount' => 0, 'GiftsStarted' => false,
            'GiftDebtAmount' => 0, 'Currency' => ['CurrencyCode' => $s['currency'], 'CurrencySymbol' => '', 'FractionDigit' => 2],
            'DisableCashGame' => false];
    }

    // ---- frames ------------------------------------------------------------------------

    /** A row of the players list: `b` a bet, `c` a cash-out. */
    private function players(CrashTable $table, string $kind, CrashBet $bet): void
    {
        $s = $table->setup();
        $a = implode('_', [$this->name($table), sprintf('%.12F', $bet->stake / self::RATE), sprintf('%.2F', $bet->stake),
            $kind === 'c' ? $bet->x : 0, $kind === 'c' && $bet->win > 0 ? sprintf('%.12F', $bet->win / self::RATE) : 0,
            $table->wireState['counter'] ?? '', $bet->slot, $s['currency'], 2]);
        $this->push($table, 'g', [['M' => $kind, 'I' => ['a' => $a]]]);
    }

    /**
     * The player's name as the players list shows it: the client splits its
     * rows on `_`, so none may be in it.
     */
    private function name(CrashTable $table): string
    {
        $u = trim(str_replace('_', '', $table->setup()['user'])) ?: 'Player';

        return mb_strlen($u) > 2 ? mb_substr($u, 0, 1).'***'.mb_substr($u, -2) : $u.'***';
    }

    /** @return list<array<string, mixed>> the player's last bets, oldest first ("My Bets") */
    private function clientSpins(CrashTable $table): array
    {
        $s = $table->setup();

        return array_map(fn (array $b) => ['ClientName' => $this->name($table), 'SpinNumber' => $b['round'], 'BetAmount' => $b['stake'],
            'WonAmount' => $b['win'], 'CashoutCoefficient' => $b['x'], 'Coefficient' => (float) $b['crash'], 'Bets' => null, 'Balance' => 0,
            'SpinDate' => $b['at'], 'SpinTimeParsed' => substr($b['at'], 11, 8),
            'Currency' => ['CurrencyCode' => $s['currency'], 'CurrencySymbol' => '', 'FractionDigit' => 2]], $table->myBets(24));
    }

    private function push(CrashTable $table, string $method, array $args): void
    {
        $table->send((string) json_encode(['C' => 'd-'.$this->msgId($table), 'M' => [['H' => 'h', 'M' => $method, 'A' => $args]]]));
    }

    private function msgId(CrashTable $table): string
    {
        $n = (int) ($table->wireState['msg'] ?? 1);
        $table->wireState['msg'] = $n + 1;

        return strtoupper(dechex($n)).'-B,'.strtoupper(dechex($n));
    }
}
