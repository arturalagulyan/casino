<?php

namespace App\Services\GamePlay\Aristocrat;

use App\Services\GamePlay\NetEnt\BetboySite;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * A Betboy DEMO session of an Aristocrat game (fun money only), played the way
 * its client plays it: form POSTs `cmd=<command>&session=<id>&…` to the game
 * server, JSON back (`{"status":"success","content":{…}}`). Two clients share it:
 *
 *   *_html   a jQuery / PIXI loader, `ah/indexNew.html?s=<base64 server>&session=<id>`,
 *            server `https://<session>/ah/spin.php`
 *   *_at     a Cocos Creator build, Betboy's launch page itself, the server in its
 *            `wz=` parameter (6 junk characters + base64) — `…/skvCore/WebEngine.php`
 *
 *   gameInit   balance (cents), betInfo {denomination, bet, lines}, betSettings
 *   gameSpin   {lines, bet, denomination}: win (cents, already in the balance),
 *              winLines, freeSpin {current, add, total, totalWin} — free spins are
 *              more gameSpins until current reaches total
 *   gameGamble {color: red|black}, gameTakeWin
 */
class AristocratLiveClient
{
    private readonly Client $http;

    /** @var array<string, mixed> */
    public array $init = [];

    /** @var array<string, mixed> */
    public array $info = [];

    private int $balance = 0;

    public string $key = '';

    public function __construct(public readonly string $server, public readonly string $session, public readonly string $page, public readonly string $pageUrl)
    {
        $this->http = new Client(['http_errors' => false, 'timeout' => 30, 'headers' => ['User-Agent' => 'Mozilla/5.0']]);
    }

    public static function cocos(string $key): bool
    {
        return str_ends_with($key, '_at');
    }

    /** A fresh demo session of `$key` (Betboy only launches demos here). */
    public static function launch(BetboySite $betboy, string $key): self
    {
        if (self::cocos($key)) {
            $url = $betboy->launchUrl($key);
            $html = Http::withUserAgent('Mozilla/5.0')->timeout(30)->get($url)->body();
            if (! preg_match("#wz=([A-Za-z0-9+/=]{7,})'#", $html, $w) || ! str_starts_with((string) ($server = base64_decode(substr($w[1], 6))), 'https://')) {
                throw new RuntimeException('Not an Aristocrat (Cocos) launch page: no wz= server');
            }

            $c = new self($server, 'sessionid', $html, $url);
            $c->key = preg_replace('/_\d*_?at$/', '', $key) ?? $key;

            return $c;
        }
        $d = $betboy->demo($key);
        if (! str_contains($d['page'], '/ah/indexNew.html')) {
            throw new RuntimeException("{$key}: not the Aristocrat PIXI client ({$d['page']})");
        }
        parse_str((string) parse_url($d['page'], PHP_URL_QUERY), $q);
        $server = base64_decode((string) ($q['s'] ?? ''));
        if (! str_starts_with($server, 'https://') || ($q['session'] ?? '') === '') {
            throw new RuntimeException("Not an Aristocrat launch page: {$d['page']}");
        }
        $html = Http::withUserAgent('Mozilla/5.0')->timeout(30)->get($d['page'])->body();

        $c = new self($server, (string) $q['session'], $html, $d['page']);
        $c->key = $key;

        return $c;
    }

    /** @return array<string, mixed> the gameInit reply's content */
    public function open(): array
    {
        if (! str_contains($this->server, 'WebEngine')) {
            $this->info = $this->call('sessionInfo', ['mobile' => 'false']);
        }
        $this->init = $this->call('gameInit');
        if (! isset($this->init['balance'], $this->init['betInfo']['lines'])) {
            throw new RuntimeException('Aristocrat gameInit: '.mb_strimwidth((string) json_encode($this->init), 0, 300));
        }
        if (! empty($this->init['restore']) && ! empty($this->init['freeSpin'])) {
            throw new RuntimeException('Aristocrat gameInit: a round left open');
        }
        $this->balance = (int) $this->init['balance'];

        return $this->init;
    }

    public function balance(): int
    {
        return $this->balance;
    }

    /** Lines a round is played on (fixed per game). */
    public function lines(): int
    {
        return max(1, (int) $this->init['betInfo']['lines']);
    }

    /** Cents a round costs at bet 1 — learned from the balance (some games add to the lines' cost: Lucky 88's 25 lines cost 30). */
    public ?int $cost = null;

    /** What a round is expected to cost (until one has been played: a cent a line). */
    public function stake(): int
    {
        return $this->cost ?? (int) round($this->lines() * (float) $this->init['betInfo']['denomination'] * 100);
    }

    /**
     * One whole round at bet 1 — the paid spin, then its free spins.
     *
     * @return array{win: int, steps: list<array{cmd: string, req: string, reply: string}>}
     */
    public function round(): array
    {
        $start = $this->balance;
        $args = ['lines' => $this->lines(), 'bet' => 1, 'denomination' => $this->init['betInfo']['denomination']]
            + (str_contains($this->server, 'WebEngine') ? ['scene' => 1, 'isTurbo' => 0] : []);
        $steps = [];
        for ($i = 0; $i < 500; $i++) {
            [$reply, $raw, $req] = $this->exchange('gameSpin', $args);
            if (! isset($reply['balance'], $reply['win'])) {
                throw new RuntimeException('Aristocrat gameSpin: '.mb_strimwidth($raw, 0, 300));
            }
            $steps[] = ['cmd' => 'gameSpin', 'req' => $req, 'reply' => $raw];
            if (self::choicePending($reply)) {   // free spins to choose (5 Dragons' colours …): a pick at random
                [$reply, $raw, $req] = $this->pick($args);
                $steps[] = ['cmd' => 'gamePick', 'req' => $req, 'reply' => $raw];
            }
            if (! self::freeSpinsLeft($reply)) {
                break;
            }
        }
        if (self::freeSpinsLeft($reply)) {
            throw new RuntimeException('Aristocrat: free spins never ended');
        }
        $this->balance = (int) $reply['balance'];
        $win = 0;
        foreach ($steps as $st) {
            $win += (int) (json_decode($st['reply'], true)['content']['win'] ?? 0);
        }
        $cost = $start - $this->balance + $win;
        if ($cost <= 0 || ($this->cost !== null && $cost !== $this->cost)) {
            throw new RuntimeException("Aristocrat: a round cost {$cost} (".($this->cost ?? '?').' before) — the replies\' wins and the balance disagree');
        }
        $this->cost = $cost;

        return ['win' => $win, 'cost' => $cost, 'steps' => $steps];
    }

    /** The options a choice of free spins is picked from — the values the client sends (game by game; else numbers). */
    public const array PICKS = ['5_dragons' => ['black', 'blue', 'red', 'white', 'yellow'], '5_koi' => ['black', 'blue', 'red', 'white', 'yellow']];

    /** @param array<string, mixed> $reply a gameSpin reply's content */
    public static function choicePending(array $reply): bool
    {
        return is_array($reply['freeSpin'] ?? null) && (int) ($reply['freeSpin']['total'] ?? 0) === -1;
    }

    /**
     * A pick of the free spins on offer, at random among the options the server takes.
     *
     * @param  array<string, mixed>  $args
     * @return array{0: array<string, mixed>, 1: string, 2: string}
     */
    private function pick(array $args): array
    {
        $options = self::PICKS[$this->key] ?? [0, 1, 2, 3, 4, 5];
        shuffle($options);
        foreach ($options as $o) {
            try {
                return $this->exchange('gamePick', ['pick' => $o] + $args);
            } catch (RuntimeException) {
                continue;   // not an option here
            }
        }
        throw new RuntimeException('Aristocrat: no pick taken of '.implode(',', $options));
    }

    /** @param array<string, mixed> $reply a gameSpin reply's content */
    public static function freeSpinsLeft(array $reply): bool
    {
        $fs = $reply['freeSpin'] ?? [];

        return is_array($fs) && isset($fs['total']) && (int) ($fs['current'] ?? 0) < (int) $fs['total'];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed> the reply's content
     */
    public function call(string $cmd, array $args = []): array
    {
        return $this->exchange($cmd, $args)[0];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{0: array<string, mixed>, 1: string, 2: string} content, raw reply, raw request
     */
    private function exchange(string $cmd, array $args = []): array
    {
        $req = http_build_query(['cmd' => $cmd, 'session' => $this->session] + $args);
        $raw = (string) $this->http->post($this->server, ['body' => $req, 'headers' => ['Content-Type' => 'application/x-www-form-urlencoded']])->getBody();
        $reply = (array) (json_decode($raw, true) ?? []);
        if (($reply['status'] ?? '') !== 'success') {
            throw new RuntimeException("Aristocrat {$cmd}: ".mb_strimwidth($raw, 0, 300));
        }

        return [(array) ($reply['content'] ?? []), $raw, $req];
    }
}
