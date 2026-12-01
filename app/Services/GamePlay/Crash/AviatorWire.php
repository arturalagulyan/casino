<?php

namespace App\Services\GamePlay\Crash;

use Throwable;

/**
 * Spribe's Aviator client as Betboy serves it: SmartFoxServer 2X over a
 * WebSocket (zone `aviator_core`), its game in extension requests
 * `<cmd>Handler` ({@see Sfs2x}).
 *
 *   handshake (c0 a0), login (c0 a1)     → `init`: round, stage, balance, limits, history
 *   betHandler {bet, betId, autoCashOut?} → newBalance, bet, updateCurrentBets
 *   cancelBetHandler {betId}              → cancelBet, newBalance, updateCurrentBets
 *   cashOutHandler {betId}                → cashOut, newBalance, updateCurrentCashOuts
 *   PING_REQUEST                          → PING_RESPONSE
 *
 * pushed: changeState (1 bets, 2 flying, 3 crashed), x (every tick; the last
 * one with crashX), currentMultiplier + roundChartInfo at the crash.
 * Auto cash-out is the server's (betHandler's autoCashOut).
 */
final class AviatorWire implements CrashWire
{
    private const string AVATAR = 'av-23.png';

    public function timings(): CrashTimings
    {
        return new CrashTimings(betting: 5000, pause: 3500, tick: 100, heartbeat: 15000);
    }

    public function binary(): bool
    {
        return true;
    }

    public function open(CrashTable $table): void {}

    public function message(CrashTable $table, string $frame): void
    {
        try {
            $packet = Sfs2x::decode($frame);
        } catch (Throwable) {
            return;
        }
        $c = (int) ($packet['c'] ?? -1);
        $a = (int) ($packet['a'] ?? -1);
        $p = (array) ($packet['p'] ?? []);

        if ($c === 0 && $a === 0) {
            $table->send(Sfs2x::system(0, ['tk' => '', 'ct' => 1024, 'ms' => 10000]));

            return;
        }
        if ($c === 0 && $a === 1) {
            $table->send(Sfs2x::system(1, ['zn' => (string) ($p['zn'] ?? 'aviator_core'), 'un' => (string) ($p['un'] ?? ''),
                'id' => 1, 'pi' => Sfs2x::short(0), 'rl' => [], 'p' => Sfs2x::obj(['_sid' => substr(md5($table->wallet->token), 0, 15)])]));
            $table->wireState['in'] = true;
            $this->init($table);

            return;
        }
        if ($c !== 1) {
            return;
        }
        $cmd = (string) ($p['c'] ?? '');
        $args = (array) ($p['p'] ?? []);
        match ($cmd) {
            'PING_REQUEST' => $this->push($table, 'PING_RESPONSE', []),
            'betHandler' => $this->bet($table, $args),
            'cancelBetHandler' => $this->cancel($table, $args),
            'cashOutHandler' => $this->cashOut($table, $args),
            'currentBetsInfoHandler' => $this->push($table, 'currentBetsInfo', $this->betsInfo($table)),
            'previousRoundInfoHandler' => $this->push($table, 'previousRoundInfoResponse', ['bets' => [],
                'roundInfo' => Sfs2x::obj(['roundId' => (int) ($table->history(1)[0]['round'] ?? 0), 'multiplier' => (float) ($table->history(1)[0]['x'] ?? 1.0)])]),
            'betHistoryHandler' => $this->push($table, 'betHistoryResponse', ['bets' => [], 'isMorePagesAvailable' => false]),
            default => null,
        };
    }

    public function betting(CrashTable $table): void
    {
        if (! isset($table->wireState['in'])) {
            return;
        }
        $now = $table->clock->now();
        $this->push($table, 'changeState', ['newStateId' => 1, 'roundId' => $table->round, 'serverTime' => $now,
            'betStateEndTime' => $now + $table->bettingLeft(), 'timeLeft' => (int) round($table->bettingLeft())]);
        $this->push($table, 'updateCurrentBets', $this->betsInfo($table));
    }

    public function takeoff(CrashTable $table, array $bets): void
    {
        if (! isset($table->wireState['in'])) {
            return;
        }
        foreach ($bets as $bet) {
            if ($bet->status === CrashBet::REJECTED) {   // the balance no longer covered it
                $this->push($table, 'cancelBet', ['player_id' => $this->playerId($table), 'betId' => $bet->slot]);
                $this->push($table, 'newBalance', ['newBalance' => $table->balance(), 'additionalOperatorData' => null]);
            }
        }
        $now = $table->clock->now();
        $this->push($table, 'changeState', ['newStateId' => 2, 'roundId' => $table->round, 'serverTime' => $now,
            'betStateEndTime' => $now, 'timeLeft' => 0]);
    }

    public function tick(CrashTable $table, float $multiplier): void
    {
        if (isset($table->wireState['in'])) {
            $this->push($table, 'x', ['x' => $multiplier]);
        }
    }

    public function autoCashedOut(CrashTable $table, CrashBet $bet): void
    {
        if (isset($table->wireState['in'])) {
            $this->cashed($table, $bet);
        }
    }

    public function crashed(CrashTable $table, float $x): void
    {
        if (! isset($table->wireState['in'])) {
            return;
        }
        $this->push($table, 'x', ['x' => $x, 'crashX' => $x]);
        $this->push($table, 'currentMultiplier', ['currentPayout' => $x, 'crashMultiplier' => $x]);
        $this->push($table, 'roundChartInfo', ['roundId' => $table->round, 'maxMultiplier' => $x]);
    }

    public function heartbeat(CrashTable $table): void {}

    // ---- requests ------------------------------------------------------------

    private function init(CrashTable $table): void
    {
        $s = $table->setup();
        $now = $table->clock->now();
        $stage = match ($table->phase) {
            CrashTable::BETTING => 1, CrashTable::FLYING => 2, default => 3,
        };
        $active = [];
        foreach ($table->openBets() as $bet) {
            $active[] = $this->betRow($table, $bet);
        }
        $this->push($table, 'init', [
            'stageId' => $stage, 'roundId' => $table->round, 'currentMultiplier' => $table->multiplier(),
            'betTimeLeft' => (int) round($table->bettingLeft()), 'betStateEndTime' => $now + $table->bettingLeft(), 'serverTime' => $now,
            'activeBets' => $active, 'activeFreeBetsInfo' => [],
            'user' => Sfs2x::obj(['userId' => $this->playerId($table), 'username' => $s['user'], 'balance' => $table->balance(),
                'profileImage' => self::AVATAR, 'settings' => Sfs2x::obj(['music' => true, 'sound' => true, 'secondBet' => true, 'animation' => true]),
                'clientSeed' => '']),
            'onlinePlayers' => 1,
            'roundsInfo' => array_map(fn (array $h) => Sfs2x::obj(['roundId' => (int) $h['round'], 'maxMultiplier' => (float) $h['x']]), $table->history(30)),
            'config' => Sfs2x::obj([
                'currency' => $s['currency'], 'minBet' => (float) $s['min'], 'maxBet' => (float) $s['max'], 'defaultBetValue' => (float) $s['default'],
                'betOptions' => array_map('floatval', $s['options']), 'betPrecision' => 2, 'multiplierPrecision' => 2, 'fullBetTime' => 5000,
                'backToHomeActionType' => 'navigate',
                'autoCashOut' => Sfs2x::obj(['minValue' => 1.01, 'defaultValue' => 1.1, 'maxValue' => 1000.0]),
                'chat' => Sfs2x::obj(['isEnabled' => false, 'isGifsEnabled' => false, 'maxMessageLength' => 160, 'maxMessages' => 70,
                    'promo' => Sfs2x::obj(['isEnabled' => false]),
                    'rain' => Sfs2x::obj(['isEnabled' => false, 'defaultNumOfUsers' => 5, 'maxNumOfUsers' => 10, 'minNumOfUsers' => 3, 'rainMaxBet' => 10, 'rainMinBet' => 0.1]),
                    'sendMessageDelay' => 5000]),
                'isMultipleBetsEnabled' => true, 'isAutoBetFeatureEnabled' => true, 'isBalanceValidationEnabled' => false,
                'isBetTimerBranded' => true, 'isFreeBetsEnabled' => false, 'isShowActivePlayersWidget' => true, 'isShowTotalWinWidget' => true,
                'isUseMaskedUsername' => true, 'onLockUIActions' => 'cancelBet', 'maxUserWin' => (float) $s['max_win'],
            ]),
        ]);
    }

    private function bet(CrashTable $table, array $args): void
    {
        $slot = (int) round((float) ($args['betId'] ?? 1));
        $auto = isset($args['autoCashOut']) ? (float) $args['autoCashOut'] : null;
        $bet = $table->placeBet($slot, (float) ($args['bet'] ?? 0), $auto);
        if (is_string($bet)) {
            $this->push($table, 'bet', ['betId' => $slot, 'errorMessage' => $bet === 'funds' ? 'Insufficient balance' : 'Bet not accepted'], $bet === 'funds' ? 402 : 400);

            return;
        }
        $balance = $table->balance();
        $this->push($table, 'newBalance', ['newBalance' => $balance, 'additionalOperatorData' => null]);
        $this->push($table, 'bet', ['player_id' => $this->playerId($table), 'betId' => $slot, 'bet' => $bet->stake, 'betAmount' => $bet->stake,
            'roundId' => $bet->round, 'balance' => $balance, 'additionalOperatorData' => null]);
        $this->push($table, 'updateCurrentBets', $this->betsInfo($table));
    }

    private function cancel(CrashTable $table, array $args): void
    {
        $slot = (int) round((float) ($args['betId'] ?? 1));
        $bet = $table->betInSlot($slot);
        if ($bet === null || ! $table->cancelBet($bet)) {
            $this->push($table, 'cancelBet', ['player_id' => $this->playerId($table), 'betId' => $slot, 'errorMessage' => 'Bet can not be cancelled'], 400);

            return;
        }
        $this->push($table, 'cancelBet', ['player_id' => $this->playerId($table), 'betId' => $slot]);
        $this->push($table, 'newBalance', ['newBalance' => $table->balance(), 'additionalOperatorData' => null]);
        $this->push($table, 'updateCurrentBets', $this->betsInfo($table));
    }

    private function cashOut(CrashTable $table, array $args): void
    {
        $slot = (int) round((float) ($args['betId'] ?? 1));
        $bet = $table->betInSlot($slot);
        $done = $bet ? $table->cashOut($bet) : 'state';
        if (is_string($done)) {
            $this->push($table, 'cashOut', ['cashouts' => [], 'errorMessage' => 'Cash out is not available'], 400);

            return;
        }
        $this->cashed($table, $done);
    }

    private function cashed(CrashTable $table, CrashBet $bet): void
    {
        $row = $this->cashoutRow($table, $bet);
        $this->push($table, 'cashOut', ['multiplier' => $bet->x, 'cashouts' => [$row], 'additionalOperatorData' => null]);
        $this->push($table, 'newBalance', ['newBalance' => $table->balance(), 'additionalOperatorData' => null]);
        $info = $this->betsInfo($table);
        $this->push($table, 'updateCurrentCashOuts', ['betsCount' => $info['betsCount'], 'openBetsCount' => $info['openBetsCount'],
            'totalCashOut' => $info['totalCashOut'], 'activePlayersCount' => 1, 'topPlayerProfileImages' => [self::AVATAR], 'cashouts' => [$row]]);
    }

    // ---- frames ---------------------------------------------------------------

    /** @param array<string, mixed> $params */
    private function push(CrashTable $table, string $cmd, array $params, int $code = 200): void
    {
        $table->send(Sfs2x::extension($cmd, ['code' => $code] + $params));
    }

    /** @return array<string, mixed> */
    private function betsInfo(CrashTable $table): array
    {
        $rows = [];
        $cashouts = [];
        $open = 0;
        $total = 0.0;
        foreach ($table->bets as $bet) {
            if ($bet->round !== $table->round || in_array($bet->status, [CrashBet::CANCELLED, CrashBet::REJECTED], true)) {
                continue;
            }
            $rows[] = $this->betRow($table, $bet);
            if ($bet->status === CrashBet::CASHED) {
                $cashouts[] = $this->cashoutRow($table, $bet);
                $total += $bet->win;
            } elseif ($bet->open()) {
                $open++;
            }
        }

        return ['bets' => $rows, 'betsCount' => count($rows), 'openBetsCount' => $open, 'totalCashOut' => round($total, 2),
            'activePlayersCount' => 1, 'topPlayerProfileImages' => [self::AVATAR], 'cashOuts' => $cashouts];
    }

    private function betRow(CrashTable $table, CrashBet $bet): array
    {
        $row = ['player_id' => $this->playerId($table), 'betId' => $bet->slot, 'bet' => $bet->stake, 'betAmount' => $bet->stake,
            'username' => $this->masked($table), 'profileImage' => self::AVATAR, 'currency' => $table->setup()['currency'],
            'isFreeBet' => false, 'state' => $bet->status === CrashBet::CASHED ? 'cashed' : 'active', 'roundId' => $bet->round, 'roundBetId' => $bet->id];
        if ($bet->status === CrashBet::CASHED) {
            $row += ['win' => $bet->win, 'winAmount' => $bet->win, 'payout' => $bet->x, 'multiplier' => $bet->x];
        }

        return Sfs2x::obj($row);
    }

    private function cashoutRow(CrashTable $table, CrashBet $bet): array
    {
        return Sfs2x::obj(['player_id' => $this->playerId($table), 'betId' => $bet->slot, 'winAmount' => $bet->win,
            'betAmount' => $bet->stake, 'multiplier' => $bet->x, 'currency' => $table->setup()['currency']]);
    }

    private function playerId(CrashTable $table): string
    {
        $s = $table->setup();

        return $s['user_id'].':'.$s['user'];
    }

    private function masked(CrashTable $table): string
    {
        $u = $table->setup()['user'];

        return mb_strlen($u) > 2 ? mb_substr($u, 0, 1).'***'.mb_substr($u, -1) : $u;
    }
}
