<?php

namespace App\Services\GamePlay\Nextgen;

use App\Services\GamePlay\NetEnt\BetboySite;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * A Betboy DEMO session of an Aristocrat game on NextGen's client (Zorro, Red
 * Baron, …; fun money only), played the way the client plays it: `<gdmRequest>`
 * XML POSTed to the game server, its payload `GN=<game>&PID=<player>&MSGID=…&…`;
 * the reply's payload (CDATA) is `&key=value&…` as well.
 *
 *   INIT, REELSTRIP          balance B (cents), bets BD, lines LB / reels RB, extra bet ABM
 *   BET {BPL, LB | BPR, RB}  a spin: RS stops, TW win, WS wins, B balance;
 *                            NRID=1: the round goes on
 *   FEATURE_START / FEATURE_PICK {FP=1|1|<item>|} / FEATURE_END {CFG}   a feature
 *                            the reply announced (CFG=n, FS_n=0); picks until CFR_n = NFR_n
 *   FREE_GAME                a free game, while CFGG < TFG (NFG left)
 *
 * What comes next is read off each reply; where it is ambiguous the possible
 * next messages are tried in turn — the server answers a wrong one with an empty
 * payload and no change.
 */
class NextgenLiveClient
{
    private readonly Client $http;

    /** @var array<string, string> */
    public array $init = [];

    public string $initRaw = '';

    public string $reelstripRaw = '';

    /** A choice game's options (its pick chooses the free games: Queen of the Nile 2, Choy Sun Doa) — picked at random; else pick 1 */
    public ?int $choices = null;

    private int $balance = 0;

    public function __construct(public readonly string $server, public readonly string $token, public readonly string $game, public readonly string $page)
    {
        $this->http = new Client(['http_errors' => false, 'timeout' => 30, 'headers' => ['User-Agent' => 'Mozilla/5.0']]);
    }

    /** A fresh demo session of `$key` (Betboy only launches demos here). */
    public static function launch(BetboySite $betboy, string $key): self
    {
        $page = $betboy->demo($key)['page'];
        parse_str((string) parse_url($page, PHP_URL_QUERY), $q);
        if (! isset($q['nyxroot'], $q['token'], $q['gamename'])) {
            throw new RuntimeException("Not a NextGen launch page: {$page}");
        }

        return new self('https://'.$q['nyxroot'], (string) $q['token'], (string) $q['gamename'], $page);
    }

    /** @return array<string, string> the INIT reply */
    public function open(): array
    {
        [$this->init, $this->initRaw] = $this->send('MSGID=INIT&MSGINDEX=1&');
        [, $this->reelstripRaw] = $this->send('MSGID=REELSTRIP&MSGINDEX=2&');
        if (! isset($this->init['B'], $this->init['BD'])) {
            throw new RuntimeException('NextGen INIT: '.mb_strimwidth($this->initRaw, 0, 300));
        }
        if (($this->init['NRID'] ?? '0') === '1') {   // a round left open (Betboy's NextGen demo player is shared): finish it
            [$r] = $this->drive($this->init, 'INIT');
            $this->init['B'] = $r['B'] ?? $this->init['B'];
        }
        $this->balance = (int) $this->init['B'];

        return $this->init;
    }

    public function balance(): int
    {
        return $this->balance;
    }

    /** Cents a round costs at the smallest bet: lines (+ the extra bet), or the reels' multiplier (RBM, for RB reels). */
    public function stake(): int
    {
        if (isset($this->init['RB'])) {
            $rbm = array_values(array_filter(explode('|', (string) ($this->init['RBM'] ?? '')), 'strlen'));

            return (int) ($rbm[(int) $this->init['RB'] - 1] ?? $this->init['RB']);
        }

        return (int) ($this->init['LB'] ?? 25) + (int) trim((string) ($this->init['ABM'] ?? '0'), '|');
    }

    /** The bet's parameters, at the smallest bet a line / reel: the game's own lines or reels and extra bet. */
    public function betParams(): string
    {
        if (isset($this->init['RB'])) {
            return 'BPR=1&RB='.$this->init['RB'].'&';
        }

        return 'BPL=1&LB='.($this->init['LB'] ?? 25).(isset($this->init['ABM']) ? '&ABPM='.trim($this->init['ABM'], '|') : '').'&';
    }

    /**
     * One whole round at the smallest bet: the spin, then every feature and
     * free game it leads to.
     *
     * @return array{win: int, cost: int, steps: list<array{cmd: string, req: string, reply: string}>}
     */
    public function round(): array
    {
        $start = $this->balance;
        [$r, $raw] = $this->send('MSGID=BET&'.$this->betParams());
        if (! isset($r['B'], $r['RS'])) {
            throw new RuntimeException('NextGen BET: '.mb_strimwidth($raw, 0, 300));
        }
        $steps = [['cmd' => 'BET', 'req' => 'MSGID=BET&'.$this->betParams(), 'reply' => $raw]];
        [$r, $more] = $this->drive($r, 'BET');
        $steps = [...$steps, ...$more];
        $this->balance = (int) $r['B'];
        $cost = $this->stake();
        $bet = self::parse($steps[0]['reply']);
        // a losing spin with nothing after it shows the cost in its balance: check it
        if (count($steps) === 1 && (int) ($bet['TW'] ?? 0) === 0 && $start - (int) $bet['B'] !== $cost) {
            throw new RuntimeException('NextGen: a spin cost '.($start - (int) $bet['B'])." — expected {$cost}");
        }
        $paid = $this->balance - $start + $cost;

        return ['win' => $paid, 'cost' => $cost, 'steps' => $steps];
    }

    /**
     * Play on from reply `$r` (to message `$last`) until the round is over.
     *
     * @param  array<string, string>  $r
     * @return array{0: array<string, string>, 1: list<array{cmd: string, req: string, reply: string}>} the last reply, the steps
     */
    private function drive(array $r, string $last): array
    {
        $steps = [];
        $cfg = $r['CFG'] ?? null;
        for ($i = 0; $i < 500; $i++) {
            $cfg = $r['CFG'] ?? $cfg;
            $candidates = self::next($last, $r, $cfg, $this->betParams(), $this->choices ? random_int(1, $this->choices) : 1);
            if ($candidates === []) {
                break;
            }
            $got = null;
            foreach ($candidates as $msg) {
                [$x, $xraw] = $this->send($msg);
                if (isset($x['MSGID'])) {
                    $got = [$msg, $x, $xraw];
                    break;
                }
            }
            if ($got === null) {
                if (in_array($last, ['FEATURE_PICK', 'FEATURE_END'], true)) {
                    break;   // nothing further takes: the round is over
                }
                throw new RuntimeException("NextGen: nothing follows {$last} — ".mb_strimwidth($xraw ?? '', 0, 200));
            }
            [$msg, $r, $raw] = $got;
            $last = (string) $r['MSGID'];
            $steps[] = ['cmd' => $last, 'req' => $msg, 'reply' => $raw];
        }

        return [$r, $steps];
    }

    /**
     * The messages that may come next, most likely first.
     *
     * @param  array<string, string>  $r  the last reply
     * @return list<string>
     */
    public static function next(string $last, array $r, ?string $cfg, string $betParams, int $pick = 1): array
    {
        $pending = $cfg !== null && isset($r['CFG']) && ($r['FS_'.$r['CFG']] ?? '1') === '0';   // a feature announced, not started
        $freeLeft = isset($r['TFG']) && (int) ($r['CFGG'] ?? 0) < (int) $r['TFG'];

        if ($last === 'INIT') {   // a round left open: whatever it is waiting for
            return ['MSGID=FREE_GAME&'.$betParams, ...array_merge(...array_map(fn ($c) => ["MSGID=FEATURE_START&CFG={$c}&",
                "MSGID=FEATURE_PICK&CFG={$c}&FP=1|1|1|", "MSGID=FEATURE_END&CFG={$c}&"], range(0, 9)))];
        }

        return match (true) {
            $last === 'FEATURE_START' => ["MSGID=FEATURE_PICK&CFG={$cfg}&FP=1|1|{$pick}|"],
            $last === 'FEATURE_PICK' && (int) ($r['CFR_'.$cfg] ?? 0) < (int) ($r['NFR_'.$cfg] ?? 0) => ["MSGID=FEATURE_PICK&CFG={$cfg}&FP=1|1|{$pick}|"],
            $last === 'FEATURE_PICK' => ["MSGID=FEATURE_END&CFG={$cfg}&", 'MSGID=FREE_GAME&'.$betParams],
            $pending => ["MSGID=FEATURE_START&CFG={$r['CFG']}&"],
            // free games left (NRID is no guide: some games answer every spin NRID=1)
            $freeLeft => ['MSGID=FREE_GAME&'.$betParams],
            default => [],
        };
    }

    /** @return array<string, string> */
    public static function parse(string $payload): array
    {
        $kv = [];   // as written: the values are not URL-encoded (`+`, `%` are themselves)
        foreach (explode('&', $payload) as $pair) {
            if ($pair !== '' && str_contains($pair, '=')) {
                [$k, $v] = explode('=', $pair, 2);
                $kv[$k] = $v;
            }
        }

        return $kv;
    }

    /** @return array{0: array<string, string>, 1: string} the reply's fields, its raw payload */
    private function send(string $payload): array
    {
        $pid = '999'.explode('@', $this->token)[0];
        $xml = '<gdmRequest><clienttype>html5</clienttype><lang>en</lang><currency>NAN</currency><mode></mode><token>'.$this->token
            .'</token><methodName>processGameMessage</methodName><payload>'.htmlspecialchars("GN={$this->game}&PID={$pid}&".$payload).'</payload></gdmRequest>';
        $body = (string) $this->http->post($this->server.'?dummy='.(int) (microtime(true) * 1000), ['body' => $xml, 'headers' => ['Content-Type' => 'text/xml']])->getBody();
        $raw = preg_match('#<!\[CDATA\[(.*?)\]\]>#s', $body, $m) ? $m[1] : '';

        return [self::parse($raw), $raw];
    }
}
