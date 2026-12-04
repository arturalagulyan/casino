<?php

namespace App\Services\GamePlay\Rpls;

use App\Services\GamePlay\NetEnt\BetboySite;
use GuzzleHttp\Client;
use RuntimeException;

/**
 * A Betboy DEMO session of an Aristocrat game on the "rpls" client (Pompeii,
 * Wild Splash: ah/wrapper2.html — Aristocrat's PIXI engine behind an adapter,
 * rpls-1.0.js; fun money only), played as the adapter plays it: JSON POSTed to
 * `<server>/ah/spin.php?action=…`.
 *
 *   init                 credits (cents), extra {line, bet}
 *   get {line, bet}      a spin: spin {reels, win_lines, win, total_win, freegames: [the
 *                        free games, each a spin of its own]} — the whole round; credits
 *                        without its win until it is taken
 *   take                 the win banked
 *   double / quad        double or nothing (red / black), or × 4 (a suit)
 */
class RplsLiveClient
{
    private readonly Client $http;

    /** @var array<string, mixed> */
    public array $init = [];

    private int $balance = 0;

    /** @param array<string, string> $params the launch page's query */
    public function __construct(public readonly string $server, public readonly array $params, public readonly string $page)
    {
        $this->http = new Client(['http_errors' => false, 'timeout' => 30, 'headers' => ['User-Agent' => 'Mozilla/5.0']]);
    }

    public static function launch(BetboySite $betboy, string $key): self
    {
        $page = $betboy->demo($key)['page'];
        parse_str((string) parse_url($page, PHP_URL_QUERY), $q);
        if (! str_contains($page, '/ah/wrapper2.html') || ! isset($q['server'], $q['game'], $q['token'])) {
            throw new RuntimeException("Not an rpls launch page: {$page}");
        }

        return new self(rtrim((string) $q['server'], '/').'/ah/spin.php', array_map('strval', $q), $page);
    }

    /** @return array<string, mixed> the init reply's result */
    public function open(): array
    {
        $this->init = $this->call('init', ['ocb_restore_cash' => true]);
        if (! isset($this->init['credits'], $this->init['extra']['line'])) {
            throw new RuntimeException('rpls init: '.mb_strimwidth((string) json_encode($this->init), 0, 300));
        }
        if ((int) ($this->init['extra']['total_win'] ?? 0) > 0) {
            $this->call('take', $this->spinArgs());
            $this->init = $this->call('init', []);
        }
        $this->balance = (int) $this->init['credits'];

        return $this->init;
    }

    public function balance(): int
    {
        return $this->balance;
    }

    /** Cents a round costs at bet 1 — learned from the first round (until then: a cent a line). */
    public ?int $cost = null;

    public function stake(): int
    {
        return $this->cost ?? $this->lines();
    }

    public function lines(): int
    {
        return (int) $this->init['extra']['line'];
    }

    /** @return array<string, mixed> */
    private function spinArgs(): array
    {
        return ['line' => $this->lines(), 'bet' => 1, 'full' => true];
    }

    /**
     * One whole round at bet 1 (its free games in it), taken.
     *
     * @return array{win: int, cost: int, steps: list<array{cmd: string, req: string, reply: string}>}
     */
    public function round(): array
    {
        $start = $this->balance;
        [$r, $raw, $req] = $this->exchange('get', $this->spinArgs());
        if (! isset($r['spin']['total_win'], $r['credits'])) {
            throw new RuntimeException('rpls get: '.mb_strimwidth($raw, 0, 300));
        }
        $win = (int) $r['spin']['total_win'];
        $cost = $start - (int) $r['credits'];
        if ($win > 0) {
            $t = $this->call('take', $this->spinArgs());
            $this->balance = (int) ($t['credits'] ?? 0);
        } else {
            $this->balance = (int) $r['credits'];
        }
        if ($this->cost !== null && $cost !== $this->cost) {
            throw new RuntimeException("rpls: a round cost {$cost} ({$this->cost} before)");
        }
        $this->cost = $cost;
        if ($this->balance - $start + $cost !== $win) {
            throw new RuntimeException("rpls: a round showing {$win} paid ".($this->balance - $start + $cost));
        }

        return ['win' => $win, 'cost' => $cost, 'steps' => [['cmd' => 'get', 'req' => $req, 'reply' => $raw]]];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed> the reply's result
     */
    public function call(string $action, array $args): array
    {
        return $this->exchange($action, $args)[0];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{0: array<string, mixed>, 1: string, 2: string}
     */
    private function exchange(string $action, array $args): array
    {
        $req = (string) json_encode(['device_uuid' => $this->params['token'], 'dkf' => 1, 'game' => $this->params['game'],
            'session' => $this->params['token']] + $args);
        $raw = (string) $this->http->post($this->server.'?action='.$action, ['body' => $req, 'headers' => ['Content-Type' => 'application/x-www-form-urlencoded']])->getBody();
        $reply = (array) (json_decode($raw, true) ?? []);
        if (($reply['code'] ?? 0) !== 200) {
            throw new RuntimeException("rpls {$action}: ".mb_strimwidth($raw, 0, 300));
        }

        return [(array) ($reply['result'] ?? []), $raw, $req];
    }
}
