<?php

namespace App\Services\GamePlay\Kkm;

use GuzzleHttp\Client;
use RuntimeException;

/**
 * A bare client for Kajot's game server as Betboy runs it, used at import time
 * to read a game's setup and record whole rounds for its outcome library. Fun
 * credits only: Betboy's DEMO launches (a per-launch host, 10000 cents).
 *
 * Wire (`<server>` = `https://<host>/skvCore/WebEngine.php?`, form posts, JSON back):
 *
 *   GET  <server>/api/environment/casinos/0/games/<id>/settings?currency=EUR
 *   POST <server>/api/1/casinos/0/games/<id>/sessions        mode=free … → setup (logic: symbols, reels, bet_set, coins…)
 *   POST <server>/api/1/casinos/0/sessions/<sid>/rounds/<n>/add
 *        lines_cnt, atomic_bet (cents), denominator, round_id, hand → the whole round,
 *        free spins included (result.freeSpinResults), balance already settled
 *   POST …/rounds/<n>/update   ended, fs_*  — progress the client reports, an ack
 */
class KajotLiveClient
{
    private Client $http;

    private int $balance = 0;

    private int $round = 0;

    /** Balance the next round's reply must start from (its stake taken off) */
    private ?int $expect = null;

    /** @var array<string, mixed> */
    public array $settings = [];

    /** @var array<string, mixed> */
    public array $init = [];

    /** Betboy's launch page (the client itself) */
    public string $page = '';

    public function __construct(public readonly string $server, public readonly string $game, private readonly string $origin)
    {
        $this->http = new Client(['timeout' => 45, 'http_errors' => false, 'headers' => [
            'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36',
            'Origin' => rtrim($origin, '/'), 'Referer' => rtrim($origin, '/').'/',
        ]]);
    }

    /** From Betboy's launch page: its session host and the game's short id. */
    public static function fromPage(string $launch, string $html): self
    {
        if (! preg_match('#var GAMEURL = "(https://[^/"]+)/kjt/([\w]+)/#', $html, $m)) {
            throw new RuntimeException("Not a Kajot launch page: {$launch}");
        }
        $client = new self($m[1].'/skvCore/WebEngine.php?', preg_replace('/_kjt_html$/', '', $m[2]), $m[1]);
        $client->page = $html;

        return $client;
    }

    /** @return array<string, mixed> the session (setup) reply */
    public function open(): array
    {
        $this->settings = $this->json($this->http->get($this->server."/api/environment/casinos/0/games/{$this->game}/settings?currency=EUR"));
        $this->init = $this->json($this->http->post($this->server."/api/1/casinos/0/games/{$this->game}/sessions", ['form_params' => [
            'mode' => 'free', 'currency' => 'EUR', 'game_id' => $this->game, 'casino_id' => 0, 'language' => 'en',
        ]]));
        if (($this->init['success'] ?? 0) !== 1 || ! isset($this->init['logic']['bet_set'], $this->init['balance'])) {
            throw new RuntimeException('Kajot session: '.mb_strimwidth((string) json_encode($this->init), 0, 300));
        }
        if (trim((string) ($this->init['currency'] ?? '')) !== '') {
            throw new RuntimeException("Kajot launch in currency {$this->init['currency']}, not a demo — refusing to stake real money.");
        }
        $this->balance = (int) $this->init['balance'];

        return $this->init;
    }

    public function balance(): int
    {
        return $this->balance;
    }

    /** The stake a round is recorded at: the smallest bet, at the smallest coin (cents). */
    public function stake(string $mode = ''): int
    {
        return (int) min(array_map('intval', (array) $this->init['logic']['bet_set'])) * (int) min(array_map('intval', (array) ($this->init['logic']['coins'] ?? [1])));
    }

    /**
     * One whole round at the smallest stake.
     *
     * @return array{bet: int, win: int, steps: list<array{cmd: string, req: string, reply: string}>}
     */
    public function round(string $mode = ''): array
    {
        $n = ++$this->round;
        $req = ['lines_cnt' => 1, 'atomic_bet' => $this->stake(), 'round_id' => $n, 'casino_id' => 0, 'denominator' => 1, 'hand' => 1];
        $raw = (string) $this->http->post($this->server."/api/1/casinos/0/sessions/sessionid/rounds/{$n}/add", ['form_params' => $req])->getBody();
        $reply = (array) (json_decode($raw, true) ?? []);
        if (($reply['success'] ?? 0) !== 1 || ! isset($reply['balance'], $reply['result']['totalWin'])) {
            throw new RuntimeException('Kajot add: '.mb_strimwidth($raw, 0, 300));
        }
        if (($reply['ended'] ?? true) !== true) {   // never seen: a round left open
            throw new RuntimeException('Kajot round not ended: '.mb_strimwidth($raw, 0, 600));
        }
        // the reply's balance is before this round's win (the client adds it at the end) —
        // and after the previous round's: what that round's reply said it won must be in it
        if ($this->expect !== null && (int) $reply['balance'] !== $this->expect - $this->stake()) {
            throw new RuntimeException("unknown reply: balance {$reply['balance']}, the rounds so far make it ".($this->expect - $this->stake()));
        }
        $win = (int) $reply['result']['totalWin'];
        // a mystery win (Puppet Show) is paid, yet left out of totalWin: the next balance counts it
        $mystery = self::mysteryWin((array) $reply['result']);
        $this->expect = (int) $reply['balance'] + $win + $mystery;
        $this->balance = $this->expect;
        if ($mystery > 0) {
            // a mystery's pay can be multiplied (a cascade's multiplier) — the round isn't kept
            // (KajotSampleCommand), so the next balance is taken as it comes
            $this->expect = null;
        }

        return ['bet' => $this->stake(), 'win' => $win,
            'steps' => [['cmd' => 'add', 'req' => http_build_query($req), 'reply' => $raw]]];
    }

    /**
     * Wins of `mystery` line wins in a result (and its free spins).
     *
     * @param  array<string, mixed>  $result
     */
    public static function mysteryWin(array $result): int
    {
        $sum = 0;
        foreach ([$result, ...array_map(fn ($fs) => (array) ($fs['result'] ?? []), (array) ($result['freeSpinResults'] ?? []))] as $r) {
            foreach ((array) ($r['lineWins'] ?? []) as $l) {
                if (($l['type'] ?? '') === 'mystery') {
                    $sum += (int) ($l['win'] ?? 0);
                }
            }
        }

        return $sum;
    }

    /** @return array<string, mixed> */
    private function json(\Psr\Http\Message\ResponseInterface $r): array
    {
        return (array) (json_decode((string) $r->getBody(), true) ?? []);
    }
}
