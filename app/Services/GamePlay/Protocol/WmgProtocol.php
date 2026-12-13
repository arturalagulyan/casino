<?php

namespace App\Services\GamePlay\Protocol;

use App\Models\WmgRound;
use App\Services\GamePlay\GameContext;
use App\Services\GamePlay\SpinResult;
use App\Services\GamePlay\Wmg\WmgLibrary;
use App\Services\GamePlay\Wmg\WmgMath;

/**
 * WMG's game server, our side: the JSON messages the client POSTs to REQUESTLINK
 * (`/wmg/{session}/engine`), one per request, its type in MTP (see WmgLiveClient for
 * the wire). Money is cents.
 *
 * A round is a recorded one ({@see WmgLibrary}, drawn at spin 1): spin 1 served as
 * recorded; spin 2 as recorded when the player keeps the holds the server suggested
 * (AHD — the client pre-selects them), else played out with {@see WmgMath}: the reels
 * the recording respun keep its stops, the ones the player let go besides are drawn,
 * and the window is paid by the prize table. Its bonus is the recording's (or, a
 * bonus the recording didn't have, another recorded one with as many scatters).
 *
 * Stakes: recorded at 25 cents on 5 lines. At another stake a recorded line win is
 * worth the prize table's entry at that stake (× whatever Betboy's server gave on
 * top — FPL rounds double some), lines 6–10 (from 200 cents up) are paid by the rule,
 * bonus prizes × stake / 25. Four Fowl Play's hands past the first play their own
 * spin 2 by the rule (never into a bonus).
 */
class WmgProtocol
{
    private const int RECORDED = 25;

    public function __construct(private readonly WmgLibrary $library) {}

    /**
     * @param  array<string, mixed>  $msg
     * @return array<string, mixed>
     */
    public function dispatch(GameContext $context, array $msg): array
    {
        $type = (string) ($msg['MTP'] ?? '');

        return match ($type) {
            'WMG_CHECK_PENDING_REQUEST' => ['WGV' => (string) ($msg['WGV'] ?? ''), 'MTP' => 'WMG_CHECK_PENDING_REPLY', 'RLD' => 'false',
                'WGD' => (string) ($msg['WGD'] ?? $this->cfg($context)['game'] ?? ''), 'PLD' => 'PDL', 'FPL' => 'false'],
            'WMG_BALANCE_REQUEST' => ['SID' => '', 'WID' => 'WID', 'TBL' => $this->cents($context), 'MTP' => 'WMG_BALANCE_REPLY', 'SBL' => '0', 'FPL' => false],
            'WMG400' => ['ACS' => false, 'ACT' => false, 'WID' => 'WID', 'PID' => 'PID', 'SEC' => (int) date('s'), 'TMT' => 100,
                'WGD' => (string) ($msg['WGD'] ?? ''), 'YEAR' => (int) date('Y'), 'SBL' => $this->cents($context), 'SID' => 'SID', 'DAY' => (int) date('j'),
                'MTP' => 'WMG400R', 'HOUR' => (int) date('G'), 'MNT' => (int) date('i'), 'MTH' => (int) date('n'), 'FPL' => false],
            'WMG_DOWNLOAD_STATISTICS' => ['MTP' => 'WMG_DOWNLOAD_STATISTICS_REPLY', 'NNM' => 'PLAYER'],
            'WMG_GAME_START1_REQUEST' => $this->spin1($context, $msg),
            'WMG_SPIN1_PHASE_COMPLETE' => $this->saved($context, 1, 'spin2ORbonus'),
            'WMG_GAME_START2_REQUEST' => $this->spin2($context, $msg),
            'WMG_SPIN2_PHASE_COMPLETE' => $this->saved($context, 2, 'bonusORidle'),
            'WMG_BONUS_GET_RESULTS_REQUEST' => $this->bonus($context),
            'WMG_PLAY_BONUS_SELECTION_REQ', 'WMG_PLAY_BONUS_MULTIPLE_SELECTION_REQ' => $this->select($context, $msg),
            'WMG_BONUS_PHASE_COMPLETE' => $this->bonusDone($context),
            default => ['MTP' => str_replace('_REQUEST', '_REPLY', $type ?: 'WMG_UNKNOWN'), 'ERS' => '0000', 'SID' => 'SID', 'PID' => 'PID', 'FPL' => false,
                'WLT' => $this->cents($context)],
        };
    }

    /** @return array<string, mixed> */
    private function cfg(GameContext $context): array
    {
        return (array) ($context->config()->template->bonus_config['wmg'] ?? []);
    }

    private function cents(GameContext $context): int
    {
        return (int) round($context->balance() * 100);
    }

    /**
     * @param  array<string, mixed>  $msg
     * @return array<string, mixed>
     */
    private function spin1(GameContext $context, array $msg): array
    {
        $cfg = $this->cfg($context);
        $multi = (bool) ($cfg['hands'] ?? false);
        $hands = $multi ? max(1, min(4, (int) ($msg['NHD'] ?? 1))) : 1;
        $bet = (int) ($msg['BET'] ?? 0);
        $stake = intdiv($bet, $hands);
        $allowed = array_slice(WmgMath::STAKES, 0, (int) ($cfg['stakes'] ?? 5));
        if ($stake * $hands !== $bet || ! in_array($stake, $allowed, true)) {
            return $this->error($context, 'WMG_SPIN1_RESULTS_REPLY', '0005');
        }
        if ($bet > $this->cents($context)) {
            return $this->error($context, 'WMG_SPIN1_RESULTS_REPLY', '0002');
        }
        $money = $bet / 100;
        $context->placeBet($money);
        $math = WmgMath::fromConfig((array) $cfg['math']);
        $k = $stake / self::RECORDED;
        $budget = min($context->bankAvailable(), $context->maxWin($money));
        $round = $this->library->pick((string) $cfg['game_key'], $context->rtpTarget(), (int) floor($budget * 100 / max(1, $k * $hands) + 1e-9));

        $steps = $round->steps;
        $s1 = (array) json_decode((string) $steps[0]['reply'], true);
        $stops = array_map('intval', array_slice(explode(',', (string) $s1['RNR']), 0, 5));
        $withheld = (bool) ($s1['FPL'] ?? false) && ! self::won($s1);   // FPL: the window's wins not paid
        $wins = $this->recordedWins($math, $s1, $stops, $stake);
        if (! $withheld && WmgMath::lineCount($stake) > 5) {
            $wins = [...$wins, ...$math->lineWins($stops, $stake, 6)];
        }
        $win = array_sum(array_column($wins, 'win'));
        $paid = $context->awardWin($win * $hands / 100);
        $context->recordRound(new SpinResult($money, $paid, [], [], 'bet', ['wmg_round' => $round->id, 'phase' => 1]),
            (string) json_encode(['round' => $round->id, 'BET' => $bet, 'NHD' => $hands]));

        $bonus = self::bonusFlag($s1);
        $ahd = array_slice(explode(',', (string) $s1['AHD']), 0, 5);
        $context->statePut(['wmg_round' => [
            'id' => $round->id, 'stake' => $stake, 'hands' => $hands, 'stops' => $stops, 'ahd' => $ahd,
            'phase' => 1, 'spin2' => $win === 0 && ! $bonus, 'bonus' => $bonus ? $this->bonusSteps($steps) : null,
        ]]);

        return $this->spinReply($context, $cfg, 1, $s1, array_fill(0, $hands, ['stops' => $stops, 'wins' => $wins, 'nsh' => (int) explode(',', (string) $s1['NSH'])[0]]),
            implode(',', array_fill(0, $multi ? 20 : 5, 0)), $hands, $stake);
    }

    /**
     * @param  array<string, mixed>  $msg
     * @return array<string, mixed>
     */
    private function spin2(GameContext $context, array $msg): array
    {
        $cfg = $this->cfg($context);
        $state = (array) $context->stateGet('wmg_round', []);
        if (($state['phase'] ?? 0) !== 1 || ! ($state['spin2'] ?? false)) {
            return $this->error($context, 'WMG_SPIN2_RESULTS_REPLY', '0006');
        }
        $round = WmgRound::query()->find($state['id']);
        $steps = $round?->steps ?? [];
        $i = array_search('start2', array_column($steps, 'cmd'), true);
        if ($round === null || $i === false) {
            return $this->error($context, 'WMG_SPIN2_RESULTS_REPLY', '0006');
        }
        $math = WmgMath::fromConfig((array) $cfg['math']);
        $stake = (int) $state['stake'];
        $hands = (int) $state['hands'];
        $s2 = (array) json_decode((string) $steps[$i]['reply'], true);
        $recorded = array_map('intval', array_slice(explode(',', (string) $s2['RNR']), 0, 5));
        $held = array_map(fn ($h) => trim((string) $h) === 'H', array_slice(explode(',', (string) ($msg['HLD'] ?? '')), 0, 5) + array_fill(0, 5, 'NH'));
        $suggested = array_map(fn ($h) => trim((string) $h) === 'H', $state['ahd']);
        $budget = (int) floor(min($context->bankAvailable(), $context->maxWin($stake * $hands / 100)) * 100);

        $results = [];
        $bonus = $state['bonus'];
        if ($held === $suggested) {
            $wins = $this->recordedWins($math, $s2, $recorded, $stake);
            if (WmgMath::lineCount($stake) > 5) {
                $wins = [...$wins, ...$math->lineWins($recorded, $stake, 6)];
            }
            $results[] = ['stops' => $recorded, 'wins' => $wins, 'nsh' => (int) explode(',', (string) $s2['NSH'])[0]];
            if (self::bonusFlag($s2)) {
                $bonus = $this->bonusSteps($steps);
            }
        } else {
            // the player's own holds: the recording's respun stops where it respun too, drawn elsewhere
            $results[] = $this->respin($math, $state['stops'], $held, $suggested, $recorded, $stake, $budget, true);
            if ($results[0]['nsh'] >= 3) {
                $bonus = $this->borrowedBonus((string) $cfg['game_key'], $results[0]['nsh']);
                if ($bonus === null) {   // none recorded to serve: not a bonus after all
                    $results[0] = $this->respin($math, $state['stops'], $held, $suggested, $recorded, $stake, $budget, false);
                }
            }
        }
        for ($h = 1; $h < $hands; $h++) {
            $results[] = $this->respin($math, $state['stops'], $held, array_fill(0, 5, true), $state['stops'], $stake, $budget, false);
        }
        $win = array_sum(array_map(fn ($r) => array_sum(array_column($r['wins'], 'win')), $results));
        $paid = $context->awardWin($win / 100);
        $context->recordRound(new SpinResult(0.0, $paid, [], [], 'freespin', ['wmg_round' => $round->id, 'phase' => 2]),
            (string) json_encode(['round' => $round->id, 'HLD' => $msg['HLD'] ?? '']));
        $state = ['phase' => 2, 'spin2' => false, 'bonus' => $results[0]['nsh'] >= 3 ? $bonus : null] + $state;
        $context->statePut(['wmg_round' => $state]);
        $snr = implode(',', array_merge(...array_fill(0, ($cfg['hands'] ?? false) ? 4 : 1, $state['stops'])));

        return $this->spinReply($context, $cfg, 2, $s2, $results, $snr, $hands, $stake);
    }

    /**
     * A spin 2 by the rule: held reels keep spin 1's stops, the ones the recording respun its
     * stops (when `$recordedFree` says so), the rest drawn. Redrawn (a few times) while it would
     * pay past `$budget` or — unless `$bonusOk` — start a bonus.
     *
     * @param  list<int>  $stops  spin 1's
     * @param  list<bool>  $held  the player's holds
     * @param  list<bool>  $recordedHeld  the holds the recording played
     * @param  list<int>  $recorded  the recording's spin 2 stops
     * @return array{stops: list<int>, wins: list<array<string, int>>, nsh: int}
     */
    private function respin(WmgMath $math, array $stops, array $held, array $recordedHeld, array $recorded, int $stake, int $budget, bool $bonusOk): array
    {
        $best = null;
        for ($try = 0; $try < 30; $try++) {
            $out = [];
            foreach ($stops as $reel => $stop) {
                $out[] = match (true) {
                    $held[$reel] => $stop,
                    ! $recordedHeld[$reel] && $try === 0 => $recorded[$reel],
                    default => random_int(0, count($math->reels[$reel]) - 1),
                };
            }
            $wins = $math->lineWins($out, $stake);
            $nsh = $math->scatters($out);
            $r = ['stops' => $out, 'wins' => $wins, 'nsh' => $nsh >= 3 ? $nsh : 0];
            $win = array_sum(array_column($wins, 'win'));
            if ($win <= $budget && ($bonusOk || $nsh < 3)) {
                return $r;
            }
            if ($best === null || ($nsh < 3 && $win < $best[1])) {
                $best = [$r, $win];
            }
        }

        return $best[0];
    }

    /**
     * Wins of a recorded spin reply at `$stake`: each the prize table's entry for it there,
     * times what Betboy paid over the table at 25 (FPL doubles).
     *
     * @param  array<string, mixed>  $reply
     * @return list<array{line: int, count: int, win: int, symbol: int}>
     */
    private function recordedWins(WmgMath $math, array $reply, array $stops, int $stake): array
    {
        if (! self::won($reply)) {
            return [];
        }
        $lines = array_map('intval', explode(',', (string) $reply['WLN']));
        $counts = array_map('intval', explode(',', (string) $reply['WSL']));
        $values = array_map('intval', explode(',', (string) $reply['WLV']));
        $hands = explode(',', (string) ($reply['HWL'] ?? ''));
        $out = [];
        foreach ($lines as $i => $line) {
            if (isset($hands[$i]) && (int) $hands[$i] > 1) {
                continue;   // another hand's (never recorded: one hand played)
            }
            $symbol = $math->paidSymbol($stops, $line, $counts[$i]);
            $base = $math->prize($symbol, $counts[$i], self::RECORDED);
            $win = $base > 0 ? (int) round($values[$i] * $math->prize($symbol, $counts[$i], $stake) / $base) : (int) round($values[$i] * $stake / self::RECORDED);
            $out[] = ['line' => $line, 'count' => $counts[$i], 'win' => $win, 'symbol' => $symbol];
        }

        return $out;
    }

    /**
     * A spin reply: the recorded one's shape, our stops and wins.
     *
     * @param  array<string, mixed>  $cfg
     * @param  array<string, mixed>  $base  the recorded reply
     * @param  list<array{stops: list<int>, wins: list<array<string, int>>, nsh: int}>  $hands
     * @return array<string, mixed>
     */
    private function spinReply(GameContext $context, array $cfg, int $phase, array $base, array $hands, string $snr, int $played, int $stake): array
    {
        $multi = (bool) ($cfg['hands'] ?? false);
        $slots = $multi ? 4 : 1;
        $rnr = $wln = $wsl = $wlv = $hwl = $wfh = $nsh = $pbn = [];
        $flat = [];
        for ($h = 0; $h < $slots; $h++) {
            $r = $hands[$h] ?? $hands[0];
            $rnr = [...$rnr, ...$r['stops']];
            $active = $h < $played;
            $wfh[] = $active ? array_sum(array_column($r['wins'], 'win')) : 0;
            $nsh[] = $active ? $r['nsh'] : 0;
            $pbn[] = $active && $r['nsh'] >= 3 && $h === 0 ? 'true' : 'false';
            if ($active) {
                foreach ($r['wins'] as $w) {
                    $flat[] = $w + ['hand' => $h + 1];
                }
            }
        }
        usort($flat, fn ($a, $b) => [$a['win'], $a['hand'], $a['line']] <=> [$b['win'], $b['hand'], $b['line']]);
        foreach ($flat as $w) {
            $wln[] = $w['line'];
            $wsl[] = $w['count'];
            $wlv[] = $w['win'];
            $hwl[] = $w['hand'];
        }
        $ahd = array_slice(explode(',', (string) $base['AHD']), 0, 5);

        return [
            'MTP' => $phase === 1 ? 'WMG_SPIN1_RESULTS_REPLY' : 'WMG_SPIN2_RESULTS_REPLY', 'PHS' => $phase, 'SID' => 'SID', 'PID' => 'PID',
            'PPR' => $phase === 1 ? 1 : 0, 'RLD' => false, 'FPL' => false, 'BET' => $stake * $played, 'PNT' => 0, 'WLT' => $this->cents($context),
            'LNS' => WmgMath::lineCount($stake), 'SNR' => $snr, 'RNR' => implode(',', $rnr),
            'AHD' => trim((string) $base['AHD']) === '' ? '' : implode(',', array_merge(...array_fill(0, $slots, $ahd))),
            'HWL' => $multi ? implode(',', $hwl) : '0', 'WFH' => implode(',', $wfh),
            'WLN' => implode(',', $wln), 'WLV' => implode(',', $wlv), 'WSL' => implode(',', $wsl),
            'NSH' => implode(',', $nsh), 'PBN' => implode(',', $pbn),
        ] + ($multi ? ['NHD' => $phase === 1 ? (string) $played : $played] : []);
    }

    /** @return array<string, mixed> */
    private function saved(GameContext $context, int $phase, string $next): array
    {
        return ['MTP' => "WMG_SPIN{$phase}_DATA_SAVED", 'PHS' => $phase, 'SID' => 'SID', 'PID' => 'PID', 'PPR' => 0, 'RLD' => false, 'FPL' => false,
            'ERS' => '0000', 'NST' => $next];
    }

    /**
     * The bonus steps of a recorded round (results, selections, phase complete) — raw replies.
     *
     * @param  list<array{cmd: string, req: string, reply: string}>  $steps
     * @return list<string>|null
     */
    private function bonusSteps(array $steps): ?array
    {
        $out = array_values(array_map(fn ($s) => (string) $s['reply'], array_filter($steps, fn ($s) => in_array($s['cmd'], ['bonus', 'select', 'done3'], true))));

        return $out === [] ? null : $out;
    }

    /** @return list<string>|null a recorded bonus started by as many scatters */
    private function borrowedBonus(string $game, int $scatters): ?array
    {
        $ids = WmgRound::query()->where('game_key', $game)->where('mode', '')->where('feature', true)->pluck('id')->shuffle();
        $any = null;
        foreach ($ids->take(40) as $id) {
            $steps = $this->bonusSteps((array) WmgRound::query()->find($id)?->steps);
            if ($steps === null) {
                continue;
            }
            $any ??= $steps;
            if ((int) explode(',', (string) (json_decode($steps[0], true)['NSH'] ?? 0))[0] === $scatters) {
                return $steps;
            }
        }

        return $any;
    }

    /** @return array<string, mixed> */
    private function bonus(GameContext $context): array
    {
        $state = (array) $context->stateGet('wmg_round', []);
        $steps = $state['bonus'] ?? null;
        if (! is_array($steps) || ($state['phase'] ?? 0) >= 3) {
            return $this->error($context, 'WMG_BONUS_GET_RESULTS_REPLY', '0006');
        }
        $k = (int) $state['stake'] / self::RECORDED;
        $g = (array) json_decode($steps[0], true);
        $end = (array) json_decode((string) end($steps), true);
        $total = (int) round(((int) $end['WLT'] - (int) $g['WLT']) * $k);
        $paid = $context->awardWin($total / 100);
        $context->recordRound(new SpinResult(0.0, $paid, [], [], 'bonus', ['wmg_round' => $state['id'], 'phase' => 3]), (string) json_encode(['round' => $state['id']]));
        $context->statePut(['wmg_round' => ['phase' => 3, 'select' => 0, 'pending' => (int) round($paid * 100)] + $state]);

        return $this->bonusReply($context, $g, $k, (int) round($paid * 100), (int) $g['WLT'], ! isset($g['WTP']));
    }

    /**
     * @param  array<string, mixed>  $msg
     * @return array<string, mixed>
     */
    private function select(GameContext $context, array $msg): array
    {
        $state = (array) $context->stateGet('wmg_round', []);
        $steps = $state['bonus'] ?? null;
        if (! is_array($steps) || ($state['phase'] ?? 0) !== 3) {
            return $this->error($context, 'WMG_PLAY_BONUS_SELECTION_REPLY', '0006');
        }
        $selects = array_slice($steps, 1, -1);
        $i = max(0, min((int) $state['select'], count($selects) - 1));
        $context->statePut(['wmg_round' => ['select' => $i + 1] + $state]);
        $k = (int) $state['stake'] / self::RECORDED;
        $g = (array) json_decode($steps[0], true);
        if ($selects === []) {
            // Haunted House RIP, Fowl Play London: windows opened in groups, recorded without their
            // replies (every outcome is in the results reply) — an ack in the reply's shape: the
            // results, the player's windows, the wallet before the bonus (the client counts the wins)
            return array_merge($this->bonusReply($context, $g, $k, (int) $state['pending'], (int) $g['WLT'], true), [
                'MTP' => str_replace('_REQ', '_REPLY', (string) $msg['MTP']), 'CKD' => (string) ($msg['CKD'] ?? ''), 'NCK' => (string) ($msg['NCK'] ?? ''), 'WTP' => '']);
        }
        $reply = $this->bonusReply($context, (array) json_decode((string) $selects[$i], true), $k, (int) $state['pending'], (int) $g['WLT'], ! isset($g['WTP']));
        foreach (['CKD', 'NCK'] as $echo) {   // the player's own pick
            if (isset($msg[$echo], $reply[$echo]) && is_scalar($msg[$echo])) {
                $reply[$echo] = is_int($reply[$echo]) ? (int) $msg[$echo] : (string) $msg[$echo];
            }
        }

        return $reply;
    }

    /** @return array<string, mixed> */
    private function bonusDone(GameContext $context): array
    {
        $state = (array) $context->stateGet('wmg_round', []);
        $steps = $state['bonus'] ?? null;
        if (! is_array($steps) || ($state['phase'] ?? 0) !== 3) {
            return $this->error($context, 'WMG_BONUS_PHASE_DATA_SAVED', '0006');
        }
        $context->statePut(['wmg_round' => ['phase' => 4, 'bonus' => null] + $state]);
        $g = (array) json_decode($steps[0], true);

        return array_merge($this->bonusReply($context, (array) json_decode((string) end($steps), true), (int) $state['stake'] / self::RECORDED, (int) $state['pending'], (int) $g['WLT'], ! isset($g['WTP'])),
            ['NST' => 'idle', 'WLT' => $this->cents($context)]);
    }

    /**
     * A recorded bonus reply at the player's stake and wallet: its wallet is ours less the bonus
     * win it hasn't shown yet (the whole win is paid when the bonus starts).
     *
     * `$windows`: the windows bonus (Haunted House…: no WTP in its results reply), whose PZB is lives, not money.
     *
     * @param  array<string, mixed>  $reply
     * @return array<string, mixed>
     */
    private function bonusReply(GameContext $context, array $reply, float $k, int $pending, int $startWallet, bool $windows): array
    {
        $shown = isset($reply['WLT']) ? (int) round(((int) $reply['WLT'] - $startWallet) * $k) : 0;
        $money = $windows ? ['PZS', 'PZG', 'PZD', 'WIN'] : ['PZB', 'PZS', 'PZG', 'PZD', 'WIN'];   // the windows bonus: PZB is lives
        if (isset($reply['WTP']) && ! is_numeric($reply['WTP']) && str_starts_with((string) $reply['WTP'], 'function')) {
            unset($reply['WTP']);
        }
        foreach ($money as $key) {
            if (isset($reply[$key]) && is_numeric($reply[$key])) {
                $v = (int) round((float) $reply[$key] * $k);
                $reply[$key] = is_string($reply[$key]) ? (string) $v : $v;
            }
        }
        if (isset($reply['BET'])) {
            $reply['BET'] = (int) round((int) $reply['BET'] * $k);
        }

        return array_merge($reply, ['WLT' => $this->cents($context) - $pending + $shown, 'FPL' => false, 'RLD' => false]);
    }

    /** @return array<string, mixed> */
    private function error(GameContext $context, string $type, string $code): array
    {
        return ['MTP' => $type, 'ERS' => $code, 'SID' => 'SID', 'PID' => 'PID', 'FPL' => false, 'RLD' => false, 'WLT' => $this->cents($context)];
    }

    /** @param array<string, mixed> $r */
    private static function won(array $r): bool
    {
        return trim((string) ($r['WLN'] ?? '')) !== '';
    }

    /** @param array<string, mixed> $r */
    private static function bonusFlag(array $r): bool
    {
        return str_contains((string) ($r['PBN'] ?? ''), 'true');
    }
}
