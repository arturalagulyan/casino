<?php

namespace App\Services\GamePlay\Wmg;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use RuntimeException;

/**
 * A bare client for WMG's game server as Betboy runs it (`*_wmg`), used at
 * import time to record whole rounds for the outcome library. Fun credits
 * only: Betboy's DEMO launches (a per-launch host, 10000 cents).
 *
 * Wire: JSON POSTed (text/plain) to `REQUESTLINK` (`https://<host>/skvCore/WebEngine.php`),
 * one message per request, its type in `MTP`:
 *
 *   WMG_CHECK_PENDING_REQUEST → _REPLY (a round left open?), WMG_BALANCE_REQUEST → TBL,
 *   WMG400 {RAM} → WMG400R {SBL} (the session; SID/PID are literally "SID"/"PID")
 *   WMG_GAME_START1_REQUEST {BET, LNS, [NHD], RNR} → WMG_SPIN1_RESULTS_REPLY
 *        {RNR reel stops (5 per hand), AHD auto-holds, WLN/WSL/WLV/HWL line wins, WFH win per hand,
 *         NSH scatters per hand, PBN bonus per hand, WLT wallet after the phase}
 *   WMG_SPIN1_PHASE_COMPLETE → WMG_SPIN1_DATA_SAVED
 *   (no win on spin 1, no bonus:) WMG_GAME_START2_REQUEST {HLD holds} → WMG_SPIN2_RESULTS_REPLY, _PHASE_COMPLETE
 *   (PBN:) WMG_BONUS_GET_RESULTS_REQUEST {NSH} → _REPLY {NCK picks, WTP win types, PZB/PZS/PZG/PZD prizes},
 *          WMG_PLAY_BONUS_SELECTION_REQ {CKD pick} × NCK → _REPLY {WIN}, WMG_BONUS_PHASE_COMPLETE → {WLT}
 *
 * The recorder plays spin 2 with the auto-holds the server suggests (as the
 * client pre-selects them).
 */
class WmgLiveClient
{
    private Client $http;

    private CookieJar $jar;

    private int $balance = 0;

    private int $mid = 0;

    /** Games whose windows bonus opens windows in groups */
    public const array MULTI_SELECT = ['hauntedhouserip', 'fowlplaylondon'];

    /** Betboy's launch page (the client itself) */
    public string $page = '';

    /** Reel stops the next round starts from */
    private string $rnr = '';

    public function __construct(public readonly string $link, public readonly string $game, public readonly int $hands = 0, public readonly int $bet = 25)
    {
        $this->jar = new CookieJar;
        $this->http = new Client(['timeout' => 45, 'http_errors' => false, 'cookies' => $this->jar, 'headers' => [
            'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36',
            'Content-Type' => 'text/plain;charset=UTF-8',
        ]]);
        $this->rnr = implode(',', array_fill(0, $hands > 0 ? 20 : 5, 0));
    }

    /** From Betboy's launch page: its session's REQUESTLINK and the game's id. */
    public static function fromPage(string $launch, string $html, int $bet = 25): self
    {
        if (! preg_match('#var REQUESTLINK = "(https://[^"]+/skvCore/WebEngine\.php)"#', $html, $m)
            || ! preg_match('#<base href="https://[^"]+/wm/(\w+)_wmg/"#', $html, $g)) {
            throw new RuntimeException("Not a WMG launch page: {$launch}");
        }
        // Four Fowl Play plays up to 4 hands (NHD, 20 reel stops)
        $hands = str_contains($html, 'prefStakePerHand') ? 1 : 0;

        return new self($m[1], $g[1], $hands, $bet);
    }

    /** @return array<string, mixed> the session (WMG400R) */
    public function open(): array
    {
        $this->send(['MTP' => 'WMG_CHECK_PENDING_REQUEST', 'WGD' => $this->game, 'WGV' => '1.0.0', 'FPL' => false]);
        $b = $this->send(['MTP' => 'WMG_BALANCE_REQUEST', 'FPL' => 'false', 'CUR' => 'EUR', 'DTE' => date('Ymd')]);
        if (! isset($b['TBL'])) {
            throw new RuntimeException('WMG balance: '.json_encode($b));
        }
        $s = $this->send(['MTP' => 'WMG400', 'FPL' => 'false', 'WGD' => $this->game, 'WGV' => '1.0.0', 'RAM' => $b['TBL']]);
        if (($s['MTP'] ?? '') !== 'WMG400R' || ! isset($s['SBL'])) {
            throw new RuntimeException('WMG session: '.json_encode($s));
        }
        $this->balance = (int) $s['SBL'];

        return $s;
    }

    public function balance(): int
    {
        return $this->balance;
    }

    public function stake(string $mode = ''): int
    {
        return $this->bet * max(1, $this->hands);
    }

    /**
     * One whole round: spin 1, spin 2 on the auto-holds (unless spin 1 won), the bonus.
     *
     * @return array{bet: int, win: int, feature: bool, steps: list<array{cmd: string, req: string, reply: string}>}
     */
    public function round(string $mode = ''): array
    {
        $steps = [];
        $start = $this->balance;
        $common = ['SID' => 'SID', 'PID' => 'PID', 'PPR' => '0'];
        $bet = ['BET' => (string) $this->stake(), 'LNS' => (string) self::lines($this->bet)] + ($this->hands > 0 ? ['NHD' => (string) $this->hands] : []);

        $s1 = $this->step($steps, 'start1', ['MTP' => 'WMG_GAME_START1_REQUEST'] + $common + ['WLT' => (string) $this->balance, 'PNT' => '0', 'FPL' => 'false', 'RLD' => 'false']
            + $bet + ['RNR' => $this->rnr, 'PHS' => '1'], 'WMG_SPIN1_RESULTS_REPLY');
        $this->step($steps, 'done1', ['MTP' => 'WMG_SPIN1_PHASE_COMPLETE'] + $common + ['FPL' => 'false', 'RLD' => 'false'], 'WMG_SPIN1_DATA_SAVED');
        $last = $s1;
        // spin 1's WLT is only right when the round ends there: with FPL true it already counts
        // a spin 2 the server has settled on — the wallet is checked at the round's end
        $wallet = $start - $this->stake() + $this->sumWin($s1);
        if (! self::won($s1) && ! self::bonus($s1)) {
            $s2 = $this->step($steps, 'start2', ['MTP' => 'WMG_GAME_START2_REQUEST'] + $common + ['WLT' => (string) $wallet, 'PNT' => '0', 'FPL' => 'false', 'RLD' => 'false']
                + $bet + ['RNR' => (string) $s1['RNR'], 'HLD' => (string) $s1['AHD'], 'PHS' => '2'], 'WMG_SPIN2_RESULTS_REPLY');
            $wallet += $this->sumWin($s2);
            if ((int) $s2['WLT'] !== $wallet) {
                throw new RuntimeException("unknown reply: spin 2 wallet {$s2['WLT']}, the round makes it {$wallet}: ".json_encode($s2));
            }
            $this->step($steps, 'done2', ['MTP' => 'WMG_SPIN2_PHASE_COMPLETE'] + $common + ['FPL' => false, 'RLD' => false], 'WMG_SPIN2_DATA_SAVED');
            $last = $s2;
        } elseif ((int) $s1['WLT'] !== $wallet) {
            throw new RuntimeException("unknown reply: spin 1 wallet {$s1['WLT']}, the round makes it {$wallet}: ".json_encode($s1));
        }
        $feature = self::bonus($last);
        if ($feature) {
            $g = $this->step($steps, 'bonus', ['MTP' => 'WMG_BONUS_GET_RESULTS_REQUEST'] + $common + ['FPL' => 'false', 'RLD' => 'false']
                + ($this->hands > 0 ? ['NHD' => (string) $this->hands] : []) + ['NSH' => (string) $last['NSH']], 'WMG_BONUS_GET_RESULTS_REPLY');
            [$won, $endMsg] = isset($g['WTP']) ? $this->pickBonus($steps, $g, $common) : $this->windowsBonus($steps, $g, $common);
            $end = $this->step($steps, 'done3', ['MTP' => 'WMG_BONUS_PHASE_COMPLETE'] + $common + ['FPL' => false, 'RLD' => false, 'WLT' => $g['WLT'], 'PNT' => 0, 'PHS' => '3',
                'BET' => $this->stake(), 'LNS' => self::lines($this->bet)] + $endMsg, 'WMG_BONUS_PHASE_DATA_SAVED');
            if ((int) $g['WLT'] !== $wallet || (int) $end['WLT'] !== $wallet + $won) {
                throw new RuntimeException("unknown reply: bonus wallet {$g['WLT']} → {$end['WLT']}, the round makes it {$wallet} + {$won}: ".json_encode($end));
            }
            $wallet = (int) $end['WLT'];
        }
        $this->balance = $wallet;
        $this->rnr = (string) $last['RNR'];

        return ['bet' => $this->stake(), 'win' => $wallet - $start + $this->stake(), 'feature' => $feature, 'steps' => $steps];
    }

    /**
     * The pick bonus (Cash Bunny, Fowl Play Gold, Yabba Dabba Dosh, Four Fowl Play): NCK picks among
     * the scatters (CKP, 1 = a scatter), the win type (WTP) already settled by the results reply.
     *
     * @param  list<array{cmd: string, req: string, reply: string}>  $steps
     * @param  array<string, mixed>  $g  the results reply
     * @param  array<string, string>  $common
     * @return array{0: int, 1: array<string, mixed>} the bonus win, the phase-complete fields
     */
    private function pickBonus(array &$steps, array $g, array $common): array
    {
        $positions = array_map('intval', array_slice(explode(',', (string) $g['CKP']), 0, 5));
        $scatters = array_keys(array_filter($positions));
        $won = 0;
        $picks = [];
        $wtp = (string) $g['WTP'];
        for ($k = 0; $k < max(1, (int) $g['NCK']); $k++) {
            $pick = $this->hands > 0 ? $k : ($scatters[$k] ?? 0) + 1;
            $picks[] = $pick;
            $req = $this->hands > 0
                ? ['CKD' => $pick, 'NCK' => (int) $g['NCK'], 'CKP' => $positions]
                : ['CKD' => (string) $pick, 'NCK' => (string) count($scatters), 'CKP' => implode(',', $positions)];
            $sel = $this->step($steps, 'select', ['MTP' => 'WMG_PLAY_BONUS_SELECTION_REQ'] + $common + ['FPL' => 'false', 'PHS' => '3'] + $req, 'WMG_PLAY_BONUS_SELECTION_REPLY');
            $won += (int) ($sel['WIN'] ?? 0);
            $wtp = (string) ($sel['WTP'] ?? $wtp);
        }
        $end = $this->hands > 0
            ? ['NCK' => '', 'CKD' => implode(',', $picks), 'CKP' => (string) $g['CKP'], 'WTP' => (string) $g['WTP']]
            : ['NCK' => (string) count($scatters), 'CKD' => (string) end($picks), 'CKP' => implode(',', $positions), 'WTP' => $wtp];

        return [$won, $end];
    }

    /**
     * The windows bonus (Haunted House, Haunted House RIP, Fowl Play London): rows of five
     * windows, one row per level; the results reply settles every window's outcome in order (CKP:
     * 0 lose a life, 1 win PZS, 2 super win PZG, 3 level up, 4 big win PZD) and the lives (PZB).
     * Windows are opened left to right on the current row until the lives, the levels or the
     * outcomes run out, or a big win.
     *
     * @param  list<array{cmd: string, req: string, reply: string}>  $steps
     * @param  array<string, mixed>  $g  the results reply
     * @param  array<string, string>  $common
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function windowsBonus(array &$steps, array $g, array $common): array
    {
        $results = array_map('intval', explode(',', (string) $g['CKP']));
        $prize = [1 => (int) $g['PZS'], 2 => (int) $g['PZG'], 4 => (int) $g['PZD']];
        if (in_array($this->game, self::MULTI_SELECT, true)) {
            // its client opens windows in groups (WMG_PLAY_BONUS_MULTIPLE_SELECTION_REQUEST) by rules
            // of its own; every outcome is in the results reply, and paid: straight to the end
            $won = array_sum(array_map(fn (int $r) => $prize[$r] ?? 0, $results));

            return [$won, ['NCK' => '', 'CKD' => [], 'CKP' => (string) $g['CKP'], 'WTP' => '']];
        }
        $lives = (int) $g['PZB'];
        $level = 1;
        $col = 0;
        $opened = [];
        $won = 0;
        foreach ($results as $r) {
            $opened[] = ++$col + 5 * ($level - 1);
            $this->step($steps, 'select', ['MTP' => 'WMG_PLAY_BONUS_SELECTION_REQ'] + $common + ['FPL' => 'false', 'PHS' => '3',
                'CKD' => (string) end($opened), 'NCK' => implode(',', $opened), 'CKP' => (string) $g['CKP']], 'WMG_PLAY_BONUS_SELECTION_REPLY');
            $won += $prize[$r] ?? 0;
            if ($r === 0) {
                $lives--;
            } elseif ($r === 3) {
                $level++;
                $col = 0;
            }
            if ($level > 7 || $r === 4 || $lives <= 0 || $col >= 5) {
                break;
            }
        }

        return [$won, ['NCK' => implode(',', $opened), 'CKD' => (string) end($opened), 'CKP' => (string) $g['CKP'], 'WTP' => (string) end($results)]];
    }

    /** Lines a stake plays: 5, 10 from the fourth stake (200) up — every WMG client's BetModel */
    public static function lines(int $bet): int
    {
        return $bet >= 200 ? 10 : 5;
    }

    /** @param array<string, mixed> $r a spin reply */
    public static function won(array $r): bool
    {
        return trim((string) ($r['WLN'] ?? '')) !== '';
    }

    /** @param array<string, mixed> $r a spin reply */
    public static function bonus(array $r): bool
    {
        return str_contains((string) ($r['PBN'] ?? ''), 'true');
    }

    /** @param array<string, mixed> $r a spin reply */
    private function sumWin(array $r): int
    {
        return array_sum(array_map('intval', array_filter(explode(',', (string) ($r['WFH'] ?? '0')), 'is_numeric')));
    }

    /**
     * @param  list<array{cmd: string, req: string, reply: string}>  $steps
     * @param  array<string, mixed>  $msg
     * @return array<string, mixed>
     */
    private function step(array &$steps, string $cmd, array $msg, string $want): array
    {
        $reply = $this->send($msg, $raw);
        if (($reply['MTP'] ?? '') !== $want) {
            throw new RuntimeException("WMG {$cmd}: wanted {$want}, got ".mb_strimwidth($raw, 0, 400));
        }
        if (isset($reply['ERS']) && $reply['ERS'] !== '0000') {
            throw new RuntimeException("WMG {$cmd}: error {$reply['ERS']}");
        }
        $steps[] = ['cmd' => $cmd, 'req' => (string) json_encode($msg), 'reply' => $raw];

        return $reply;
    }

    /**
     * @param  array<string, mixed>  $msg
     * @return array<string, mixed>
     */
    private function send(array $msg, ?string &$raw = null): array
    {
        $msg = ['MID' => sprintf('SIDPID%018x', ++$this->mid), 'WID' => 'default_wmg_session_id'] + $msg;
        for ($try = 0; ; $try++) {
            $r = $this->http->post($this->link, ['body' => json_encode($msg)]);
            $raw = (string) $r->getBody();
            $reply = json_decode($raw, true);
            if (is_array($reply)) {
                return $reply;
            }
            if ($try >= 2) {
                throw new RuntimeException("WMG {$msg['MTP']}: HTTP {$r->getStatusCode()} ".mb_strimwidth($raw, 0, 300));
            }
            usleep(500000);
        }
    }
}
