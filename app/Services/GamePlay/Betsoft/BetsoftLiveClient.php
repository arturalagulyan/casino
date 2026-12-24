<?php

namespace App\Services\GamePlay\Betsoft;

use GuzzleHttp\Client;
use RuntimeException;

/**
 * A bare client for Betsoft's game server as Betboy runs it, used at import time
 * to read a game's setup and record whole rounds for its outcome library. Fun
 * credits only: Betboy's DEMO launches (100.00).
 *
 * Wire: a form POST to https://<session host>/bs/spin.php {SID, SESSIONID, DBLINK,
 * CLIENT, CMD, TIME, CREQUESTID, …}, answered with a query string:
 *
 *   ENTER                       setup: IBETVALUES (coins), pay tables, BALANCE
 *   PLACEBET {BET: <coin index>|<lines>|<bet per line>, AUTOPLAYSPIN}
 *   DOBONUS {CHOICE?}           the round's next step, until STATE is MAIN (0 in the older games)
 *   FSTYPECHOICE {FSTYPE}       Miles Bellhouse's free spins to choose
 *
 * Everything but BALANCE is in coins, and BALANCE goes up as a round pays. At the
 * smallest coin (0.01) a coin is a cent.
 */
class BetsoftLiveClient
{
    /** Betboy's launch page */
    public string $page = '';

    public string $gameId = '';

    /** When the session was launched (it lives half an hour) */
    public int $launchedAt = 0;

    /** The ENTER reply @var array<string, string> */
    public array $setup = [];

    /** There is nothing to buy in these. @var array<string, float> */
    public array $modes = [];

    public ?int $betLevel = null;

    /** At a choice, the option to take; null: one at random */
    public ?int $choose = null;

    private int $balance = 0;

    /** The icons of the gopher's visit going on. */
    private string $icons = '';

    /** Enchanted: golden keys found so far, kept from spin to spin */
    private int $keys = 0;

    private int $sent = 0;

    private readonly Client $http;

    private function __construct(private readonly string $server, private readonly string $sid)
    {
        $this->http = new Client(['timeout' => 45, 'headers' => ['User-Agent' => 'Mozilla/5.0']]);
    }

    public static function fromPage(string $html): self
    {
        if (! preg_match('#/bs/(\w+)/index\.html\?GAMESERVERURL=([\w.-]+)&(?:amp;)?LANG=\w+&(?:amp;)?SID=(\w+)#', $html, $m)) {
            throw new RuntimeException('Not a Betsoft launch page: '.mb_strimwidth($html, 0, 300));
        }
        $client = new self("https://{$m[2]}/bs/spin.php", $m[3]);
        $client->page = $html;
        $client->gameId = $m[1];

        return $client;
    }

    /** @return array<string, string> the ENTER reply */
    public function open(): array
    {
        $r = $this->call('ENTER');
        $picked = [];
        for ($n = 0; ($r['LASTHAND'] ?? 'NO') === 'YES' && ! self::over($r) && $n < 300; $n++) {   // left in the middle of a round
            [, $next] = $this->next($r, $picked);
            $r = $next + ['LASTHAND' => 'YES'];
        }
        if ($n > 0) {
            $r = $this->call('ENTER');
        }
        $this->keys = (int) ($r['KEYS'] ?? 0);

        return $this->setup = $r;
    }

    public function balance(): int
    {
        return $this->balance;
    }

    public function bet(): int
    {
        return $this->stake();
    }

    /** Coins a spin costs: all lines, one coin each. */
    public function stake(string $mode = ''): int
    {
        return self::lines($this->setup);
    }

    /** @param array<string, string> $setup */
    public static function lines(array $setup): int
    {
        return (int) ($setup['DEFAULTNUMLINES'] ?? 0) ?: throw new RuntimeException('a setup without lines');
    }

    /**
     * One whole round, at the smallest coin.
     *
     * @return array{bet: int, win: int, feature: bool, keys: int, steps: list<array{cmd: string, req: string, reply: string}>}
     */
    public function round(string $mode = ''): array
    {
        $stake = $this->stake();
        $start = $this->balance - $stake;
        $keys = $this->keys;
        $q = ['BET' => '0|'.self::lines($this->setup).'|1', 'AUTOPLAYSPIN' => 'FALSE'];
        $r = $this->call('PLACEBET', $q);
        $steps = [$this->step('spin', $q, $r, $start)];
        $picked = [];
        for ($n = 0; ! self::over($r); $n++) {
            if ($n > 600) {
                throw new RuntimeException("{$this->gameId}: a round that does not end ({$r['STATE']})");
            }
            [$cmd, $r, $q] = $this->next($r, $picked);
            $steps[] = $this->step($cmd, $q, $r, $start);
        }
        $this->keys = (int) ($r['KEYS'] ?? 0);

        return ['bet' => $stake, 'win' => $this->balance - $start, 'feature' => count($steps) > 1, 'keys' => $keys, 'steps' => $steps];
    }

    /** @param array<string, string> $r a reply */
    public static function over(array $r): bool
    {
        return in_array($r['STATE'] ?? 'MAIN', ['MAIN', '0'], true);
    }

    /**
     * What a round waits for: free spins to choose (fs), one of the things on
     * the screen (pick), or nothing (next).
     *
     * @param  array<string, string>  $r  a reply
     * @param  string  $icons  the last CLICKMEICONS before it: only the first reply of a gopher's visit has them
     * @return array{0: 'fs'|'pick'|'next', 1: list<int>} the options
     */
    public static function choices(array $r, string $icons = ''): array
    {
        $icons = $r['CLICKMEICONS'] ?? $icons;
        if (($r['STATE'] ?? '') === '2' && $icons !== '') {   // Gold Diggers: the icons the gopher left
            return ['pick', array_map('intval', explode('|', $icons))];
        }
        if (($r['STATE'] ?? '') === 'FS_SELECT') {
            return ['fs', [0, 1, 2]];
        }
        if (($r['STATE'] ?? '') === 'FS2' && ($r['USER_SELECTION'] ?? '') === '0') {   // Book of Darkness: the fighter to choose
            return ['fs', [1, 2]];
        }
        if (isset($r['CLICKMEPOS'])) {   // Enchanted: the icons to click, by their place on the reels
            return ['pick', array_map('intval', explode('|', $r['CLICKMEPOS']))];
        }
        if (($r['STATE'] ?? '') === '1' && ! isset($r['CHOICEHISTORY'])) {   // Gold Diggers: holes to dig
            return ['pick', [0, 1, 2, 3, 4, 5]];
        }

        return ['next', []];
    }

    /**
     * @param  array<string, string>  $r  the reply the round stands at
     * @param  list<int>  $picked
     * @return array{0: string, 1: array<string, string>, 2: array<string, string>}
     */
    private function next(array $r, array &$picked): array
    {
        $this->icons = $r['CLICKMEICONS'] ?? $this->icons;
        [$kind, $options] = self::choices($r, $this->icons);
        if ($kind === 'next') {
            $picked = [];
            try {
                return ['next', $this->call('DOBONUS'), []];
            } catch (RuntimeException $e) {
                throw new RuntimeException($e->getMessage().' after '.self::join($r), previous: $e);
            }
        }
        $left = array_values(array_diff($options, $picked)) ?: $options;
        $pick = in_array($this->choose, $left, true) ? $this->choose : $left[array_rand($left)];
        if ($kind === 'fs') {
            $fighter = $r['STATE'] === 'FS2';
            $q = [$fighter ? 'CHOICE' : 'FSTYPE' => (string) $pick];

            return ["fs:{$pick}", $this->call($fighter ? 'DOBONUS' : 'FSTYPECHOICE', $q), $q];
        }
        $picked[] = $pick;
        $q = ['CHOICE' => (string) $pick];

        return ["pick:{$pick}", $this->call('DOBONUS', $q), $q];
    }

    /** @param array<string, string> $q @param array<string, string> $r @return array{cmd: string, req: string, reply: string} */
    private function step(string $cmd, array $q, array $r, int $start): array
    {
        $r['BALANCE'] = (string) ($this->balance - $start);
        unset($r['RESULT'], $r['BONUSBALANCE'], $r['GID'], $r['TIME'], $r['END']);   // the same on every reply: put back when served

        return ['cmd' => $cmd, 'req' => self::join($q), 'reply' => self::join($r)];
    }

    /** @param array<string, string> $p @return array<string, string> */
    private function call(string $cmd, array $p = []): array
    {
        $raw = (string) $this->http->post($this->server, ['form_params' => ['SID' => $this->sid, 'SESSIONID' => $this->sid, 'DBLINK' => 'dbLink', 'CLIENT' => 'FLASH',
            'CMD' => $cmd, 'TIME' => (string) (int) (microtime(true) * 1000)] + $p + ['CREQUESTID' => (string) ++$this->sent]])->getBody();
        $r = self::parse($raw);
        if (($r['RESULT'] ?? '') !== 'OK' || ! isset($r['BALANCE'])) {
            throw new RuntimeException("{$this->gameId} {$cmd}: ".mb_strimwidth($raw, 0, 200));
        }
        $this->balance = (int) round((float) $r['BALANCE'] * 100);

        return $r;
    }

    /** @return array<string, string> */
    public static function parse(string $raw): array
    {
        $r = [];
        foreach (explode('&', $raw) as $pair) {   // not parse_str: values hold characters it would decode
            [$k, $v] = explode('=', $pair, 2) + [1 => ''];
            $r[$k] = $v;
        }

        return $r;
    }

    /** @param array<string, string> $r */
    public static function join(array $r): string
    {
        return implode('&', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($r), $r));
    }
}
