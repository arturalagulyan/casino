<?php

namespace App\Services\GamePlay\Gaminator;

use GuzzleHttp\Client;
use RuntimeException;

/**
 * A Betboy DEMO session of a Gaminator game (fun money only), played the way
 * its client plays it: `GET serverUrl?params={"command":…,"params":{…}}`.
 *
 *   init      balance, bets (cents a line), default lines, paytable
 *   spin      {betlines, coinsperline}: field, win, linesDetail, scatterWin, …;
 *             a free-games trigger adds freespins / freespins_left / special,
 *             and every free game is another `spin` until freespins_left is gone
 *             (the last one's balance has the free games' total in it); a
 *             `respinReel` asks for one more spin, free, that re-evaluates the board
 *   double    double or nothing on the win (no choice sent)
 *   collect   the win banked
 */
class GaminatorLiveClient
{
    private readonly Client $http;

    /** @var array<string, mixed> */
    public array $init = [];

    private int $balance = 0;

    public function __construct(public readonly string $server, public readonly string $page)
    {
        $this->http = new Client(['http_errors' => false, 'timeout' => 30, 'headers' => ['User-Agent' => 'Mozilla/5.0']]);
    }

    /** From Betboy's launch page (the client itself): `window.serverUrl="https://<session>/nmh/spin.php"`. */
    public static function fromPage(string $html): self
    {
        if (! preg_match('#window\.serverUrl="(https://[a-z0-9.-]+/nmh/spin\.php)"#', $html, $m)) {
            throw new RuntimeException('Not a Gaminator launch page: no serverUrl');
        }

        return new self($m[1], $html);
    }

    /** @return array<string, mixed> the init reply's params */
    public function open(): array
    {
        $this->init = $this->call('init');
        if (! isset($this->init['balance'], $this->init['bets'], $this->init['defaultLines'])) {
            throw new RuntimeException('Gaminator init: '.mb_strimwidth((string) json_encode($this->init), 0, 300));
        }
        if (($this->init['freespins_left'] ?? 0) > 0 || ($this->init['win'] ?? 0) > 0) {
            throw new RuntimeException('Gaminator init: a round left open — '.mb_strimwidth((string) json_encode($this->init), 0, 300));
        }
        $this->balance = (int) $this->init['balance'];

        return $this->init;
    }

    public function balance(): int
    {
        return $this->balance;
    }

    /** Lines a round is recorded on: every line the game has (its default). */
    public function lines(): int
    {
        return max(1, (int) ($this->init['defaultLines'] ?? 1));
    }

    /**
     * One whole round at 1 cent a line on every line — the paid spin, then
     * its free games — collected.
     *
     * @return array{win: int, steps: list<array{cmd: string, req: string, reply: string}>}
     */
    public function round(): array
    {
        $start = $this->balance;
        $params = ['betlines' => $this->lines(), 'coinsperline' => 1];
        $steps = [];
        for ($i = 0; $i < 500; $i++) {
            [$reply, $raw, $req] = $this->exchange('spin', $params);
            if (! isset($reply['field'], $reply['balance'])) {
                throw new RuntimeException('Gaminator spin: '.mb_strimwidth($raw, 0, 300));
            }
            $steps[] = ['cmd' => 'spin', 'req' => $req, 'reply' => $raw];
            // free games go on while some are left; a respin (Diamond Trio: respinReel) is the round's next spin
            if ((int) ($reply['freespins_left'] ?? 0) <= 0 && empty($reply['respinReel'])) {
                break;
            }
        }
        if ((int) ($reply['freespins_left'] ?? 0) > 0) {
            throw new RuntimeException('Gaminator: free games never ended');
        }
        $collect = $this->call('collect');
        if (! isset($collect['balance'])) {
            throw new RuntimeException('Gaminator collect: '.mb_strimwidth((string) json_encode($collect), 0, 300));
        }
        $this->balance = (int) $collect['balance'];

        return ['win' => $this->balance - $start + $this->lines(), 'steps' => $steps];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed> the reply's params
     */
    public function call(string $cmd, array $params = []): array
    {
        return $this->exchange($cmd, $params)[0];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{0: array<string, mixed>, 1: string, 2: string} reply params, raw reply, raw request
     */
    private function exchange(string $cmd, array $params = []): array
    {
        $req = (string) json_encode(['command' => $cmd, 'params' => (object) $params]);
        $raw = (string) $this->http->get($this->server.'?params='.rawurlencode($req))->getBody();
        $reply = (array) (json_decode($raw, true) ?? []);
        if ((int) ($reply['error'] ?? 0) !== 0) {
            throw new RuntimeException("Gaminator {$cmd}: ".mb_strimwidth($raw, 0, 300));
        }

        return [(array) ($reply['params'] ?? []), $raw, $req];
    }
}
