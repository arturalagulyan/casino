<?php

namespace App\Services\GamePlay\Playson;

use GuzzleHttp\Client;
use RuntimeException;

/**
 * A bare client for Playson's game server as Betboy runs it, used at import
 * time to read a game's setup and record whole rounds for its outcome library.
 * Fun credits only: Betboy's DEMO launches (test player `TEST…`).
 *
 * Wire: `POST {server_url}?r=<rnd>&gid=<game>&wlCode=pl_gate`, a `<client>`
 * XML message in, a `<server>` one out —
 *
 *   connect     → session, stakes (`<stakeIncrement>`, coin values in cents)
 *   reconnect   → the game's config (paytable, reels, lines, `total_bet_mult`)
 *   bet         `<bet cash="<coin>"/>` — a spin; also every free spin / respin
 *   next        the same, while the server's status is `next`
 *   bonus       `<action round="<n>"/>` — a Hold-and-Win round (status `bonus`)
 *   freespin    `<freespin type="<600+n>"/>` — the free-spins choice (`*_choice` state)
 *
 * A `bet` / `next` must carry the client's `<debug user_cash bet_cash/>` with
 * bet_cash = the round's total bet (coin × the game's multiplier), or the
 * server answers nothing. A round is over when the state is `idle` again.
 */
class PlaysonLiveClient
{
    private const array BET_ATTRS = ['snd' => '1', 'spn' => '2', '_uip' => '', 'dwnl' => '10', '_btn' => '1', '_auto' => '1'];

    private Client $http;

    private string $session = '';

    private int $credit = 0;

    private int $coin = 0;

    /** coin × this = the total bet */
    public int $mult = 0;

    /** @var list<int> coin values (cents) */
    public array $stakes = [];

    public string $connect = '';

    public string $reconnect = '';

    /** Betboy's launch page the client came from (the game's own page) */
    public string $page = '';

    /** the free-spins choice values the server took, learned per game */
    private ?array $choices = null;

    public function __construct(public readonly string $server, public readonly string $game, private readonly string $key, private readonly string $origin)
    {
        $this->http = new Client(['timeout' => 45, 'http_errors' => false, 'headers' => [
            'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36',
            'Origin' => rtrim($origin, '/'), 'Referer' => $origin, 'Content-Type' => 'text/plain;charset=UTF-8',
        ]]);
    }

    /** From Betboy's launch page (the client itself): its server_url, game and player key. */
    public static function fromPage(string $launch, string $html): self
    {
        if (! preg_match("#server_url=([^&'\"]+)#", $html, $s) || ! preg_match("#[?&']game=([a-z0-9_]+)#", $html, $g)
            || ! preg_match('#\bkey=([A-Za-z0-9]+)#', $html, $k)) {
            throw new RuntimeException("Not a Playson launch page: {$launch}");
        }
        if (! str_starts_with($k[1], 'TEST')) {   // Betboy's demo player — anything else could be real money
            throw new RuntimeException("Playson launch for player {$k[1]}, not a demo (TEST…) one — refusing to stake real money.");
        }

        $client = new self($s[1], $g[1], $k[1], $launch);
        $client->page = $html;

        return $client;
    }

    /** connect + reconnect. @return array{connect: string, reconnect: string} */
    public function open(): array
    {
        $this->connect = $this->send('connect', '<debug build_date="1639755273848" build_version="10.108.2.15"></debug>', [
            'playerguid' => $this->key, 'gameid' => $this->game, 'platform' => 'desk', 'engine_type' => 'unicore',
            'engine_version' => '14.115', 'wl' => 'pl_gate', 'snd' => '1', 'spn' => '0', '_uip' => '', 'dwnl' => '10',
            'iif' => '0', 'ourl' => $this->origin, 'furl' => $this->origin,
        ]);
        if (! preg_match('/<server[^>]*\bsession="([^"]+)"/', $this->connect, $m)) {
            throw new RuntimeException('Playson connect: '.mb_strimwidth($this->connect, 0, 300));
        }
        $this->session = $m[1];
        $this->reconnect = $this->send('reconnect', '', ['snd' => '1', 'spn' => '0', '_uip' => '', 'dwnl' => '10']);
        if (! str_contains($this->reconnect, 'status="ok"')) {
            throw new RuntimeException('Playson reconnect: '.mb_strimwidth($this->reconnect, 0, 300));
        }
        if (! preg_match('#<stakeIncrement>([^<]+)#', $this->connect.$this->reconnect, $m)) {
            throw new RuntimeException('Playson connect names no stakes');
        }
        $this->stakes = array_values(array_filter(array_map('intval', explode(',', $m[1]))));
        sort($this->stakes);
        $this->credit = self::cash($this->reconnect) ?? self::cash($this->connect) ?? 0;
        if (! preg_match('/current_state="idle"/', $this->reconnect)) {
            throw new RuntimeException('Playson session opened mid-round: '.mb_strimwidth($this->reconnect, 0, 200));
        }

        return ['connect' => $this->connect, 'reconnect' => $this->reconnect];
    }

    public function credit(): int
    {
        return $this->credit;
    }

    /**
     * The total-bet multiplier: what bet_cash the server takes for a coin.
     * The config's `total_bet_mult` and line count are tried first — the first
     * spin answered is the round recorded.
     *
     * @return list<int>
     */
    public function multCandidates(): array
    {
        $tbm = preg_match('/total_bet_mult="(\d+)"/', $this->reconnect, $m) ? (int) $m[1] : 0;
        $lines = preg_match_all('/<payline\b/', $this->reconnect);

        return array_values(array_unique(array_filter([$this->mult, $tbm, $lines, $tbm * $lines, 1, 5, 10, 20, 25, 30, 40, 50, 100, 243, 1024])));
    }

    /**
     * One whole round at coin `$coin`: the spin, then every step the server's
     * state asks for, until it is idle again.
     *
     * @return array{start_credit: int, steps: list<array{cmd: string, req: string, reply: string}>, choice: ?int}
     */
    public function round(int $coin): array
    {
        $this->coin = $coin;
        $start = $this->credit;
        $steps = [];
        $reply = '';
        foreach ($this->mult > 0 ? [$this->mult] : $this->multCandidates() as $mult) {
            $reply = $this->send('bet', $this->betBody($coin, $mult), self::BET_ATTRS);
            if (self::ok($reply)) {
                $this->mult = $mult;
                break;
            }
        }
        if (! self::ok($reply)) {
            throw new RuntimeException('Playson bet not answered: '.mb_strimwidth($reply, 0, 300));
        }
        $steps[] = ['cmd' => 'bet', 'req' => '', 'reply' => $reply];
        $bonusRound = 0;
        $choice = null;
        for ($guard = 0; ! self::idle($reply); $guard++) {
            if ($guard > 400) {
                throw new RuntimeException('Playson round never ends');
            }
            $status = self::status($reply);
            $state = self::state($reply);
            if ($status === 'bonus' || $state === 'bonus') {
                $bonusRound++;
                [$cmd, $req] = ['bonus', "<action round=\"{$bonusRound}\"></action>"];
                $reply = $this->send($cmd, $req);
            // the choice: once a round (after it the state still reads `fs_choice`, with choice_wait="0")
            } elseif ($choice === null && (str_contains($state, 'choice') || preg_match('/\bchoice_wait="1"/', $reply))) {
                [$cmd, $req, $reply, $choice] = $this->choose($reply);
            } else {
                $cmd = $status === 'next' ? 'next' : 'bet';
                $req = '';
                $reply = $this->send($cmd, $this->betBody($coin, $this->mult), self::BET_ATTRS);
            }
            if (! self::ok($reply)) {
                throw new RuntimeException("Playson {$cmd} (state {$state}, status {$status}) not answered: ".mb_strimwidth($reply, 0, 300));
            }
            $steps[] = ['cmd' => $cmd, 'req' => $req, 'reply' => $reply];
        }

        return ['start_credit' => $start, 'steps' => $steps, 'choice' => $choice];
    }

    /**
     * The free-spins choice: a random one of what the game offers
     * (`freegame_possible_symbols` + `client_response_start_val`, else 601 …).
     *
     * @return array{0: string, 1: string, 2: string, 3: int}
     */
    private function choose(string $reply): array
    {
        if ($this->choices === null) {
            $base = preg_match('/client_response_start_val="(\d+)"/', $this->reconnect, $m) ? (int) $m[1] : 600;
            $symbols = preg_match('/freegame_possible_symbols="([\d,]+)"/', $this->reconnect, $m)
                ? array_map('intval', explode(',', $m[1])) : range(1, 6);
            $this->choices = array_map(fn (int $s) => $base + $s, $symbols);
        }
        $tries = $this->choices;
        shuffle($tries);
        $last = '';
        foreach ($tries as $type) {
            $req = "<freespin type=\"{$type}\"></freespin>";
            $last = $this->send('freespin', $req);
            if (! self::ok($last)) {   // Rome's client adds its <debug>, as to a bet
                $last = $this->send('freespin', $req.$this->debug($this->coin, $this->mult));
            }
            if (self::ok($last)) {
                return ['freespin', $req, $last, $type];
            }
            $this->choices = array_values(array_diff($this->choices, [$type]));   // not a choice this game has
        }
        throw new RuntimeException('Playson free-spins choice: no value answered: '.mb_strimwidth($last, 0, 300));
    }

    private function betBody(int $coin, int $mult): string
    {
        return "<bet cash=\"{$coin}\"></bet>".$this->debug($coin, $mult);
    }

    private function debug(int $coin, int $mult): string
    {
        return "<debug user_cash=\"{$this->credit}\" bet_cash=\"".($coin * $mult).'"></debug>';
    }

    /** @param array<string, string> $attrs */
    public function send(string $command, string $inner = '', array $attrs = []): string
    {
        $rnd = (string) random_int(1_000_000_000_000, 9_999_999_999_999);
        $a = $this->session !== '' ? " session=\"{$this->session}\"" : '';
        $a .= " rnd=\"{$rnd}\" command=\"{$command}\"";
        foreach ($attrs as $k => $v) {
            $a .= ' '.$k.'="'.htmlspecialchars($v, ENT_XML1 | ENT_QUOTES).'"';
        }
        $query = http_build_query(['r' => $rnd, 'gid' => $this->game, 'wlCode' => 'pl_gate']);
        for ($try = 0; ; $try++) {
            try {
                $body = (string) $this->http->post($this->server.'?'.$query, ['body' => "<client{$a}>{$inner}</client>"])->getBody();
                break;
            } catch (\GuzzleHttp\Exception\TransferException $e) {
                if ($try >= 2) {
                    throw new RuntimeException("Playson {$command}: ".$e->getMessage());
                }
                sleep(2);
            }
        }
        if (($cash = self::cash($body)) !== null) {
            $this->credit = $cash;
        }

        return $body;
    }

    public function close(): void
    {
        if ($this->session !== '') {
            try {
                $this->send('logout');
            } catch (\Throwable) {
            }
        }
        $this->session = '';
    }

    /** The balance a reply leaves (`<user_new cash>`, cents). */
    public static function cash(string $xml): ?int
    {
        return preg_match('/<user_new\b[^>]*\bcash="(-?\d+)"/', $xml, $m) ? (int) $m[1] : null;
    }

    public static function ok(string $xml): bool
    {
        return preg_match('/^\s*<server\b[^>]*\bstatus="(ok|bonus|next|bet)"/', $xml) === 1;
    }

    public static function status(string $xml): string
    {
        return preg_match('/^\s*<server\b[^>]*\bstatus="([^"]*)"/', $xml, $m) ? $m[1] : '';
    }

    public static function state(string $xml): string
    {
        return preg_match('/<state\b[^>]*\bcurrent_state="([^"]*)"/', $xml, $m) ? $m[1] : '';
    }

    /**
     * The round is over: idle again (a Hold-and-Win round ends `status="bet"`),
     * or the last free spin — whose state is still `fs`, with no free spins
     * left (`bonus_games="0"`); the server turns idle only at the next paid spin.
     */
    public static function idle(string $xml): bool
    {
        $status = self::status($xml);
        if (self::state($xml) === 'idle') {
            return in_array($status, ['ok', 'bet'], true);
        }

        return self::state($xml) === 'fs' && $status === 'ok' && preg_match('/<game\b[^>]*\bbonus_games="0"/', $xml) === 1;
    }
}
