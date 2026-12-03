<?php

namespace App\Services\GamePlay\Igrosoft;

use GuzzleHttp\Client;
use RuntimeException;

/**
 * A bare client for Igrosoft's game server as Betboy runs it, used at import
 * time to read a game's setup and record whole rounds for its outcome library.
 * Fun credits only: Betboy's DEMO launches (a per-launch host, 100 credits).
 *
 * Wire: `POST {server}<game>/<token>/<cmd>` (server `https://<host>/ish/spin.php?`,
 * token empty — the host is the session), JSON in and out:
 *
 *   init     setup (BetArray, Denominations, HelpCoef, MaxWin, LastLines…)
 *   start    {Denom, Bet, Lines} — the spin; the whole round's outcome:
 *            LineWins, BonusWins / Bonus1Wins / Bonus2Wins (bonus games,
 *            settled as a coefficient of the bet), FreeGames (every free
 *            spin), RiskCard (the double-up's dealer card) — credit not yet paid
 *   super / open / meta {super}   the super game (a pick) when the reply says NeedBonus2
 *   finish   the win collected
 *
 * Bonus-game picks (`meta {step}`) are only remembered by the server for a
 * reload; the outcome was in `start`.
 */
class IgrosoftLiveClient
{
    private Client $http;

    private int $req = 0;

    private int $credit = 0;

    /** @var array<string, mixed> */
    public array $init = [];

    /** Betboy's launch page (the client itself) */
    public string $page = '';

    public function __construct(public readonly string $server, public readonly string $game, private readonly string $origin)
    {
        $this->http = new Client(['timeout' => 45, 'http_errors' => false, 'headers' => [
            'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36',
            'Origin' => rtrim($origin, '/'), 'Referer' => $origin, 'Content-Type' => 'text/plain;charset=UTF-8',
        ]]);
    }

    /** From Betboy's launch page (the client itself): its game server and game code. */
    public static function fromPage(string $launch, string $html): self
    {
        if (! preg_match('#server:\s*"(https?://[^"]+/ish/spin\.php\?)"#', $html, $s) || ! preg_match('#\bgame:\s*"([a-z0-9]+)"#', $html, $g)) {
            throw new RuntimeException("Not an Igrosoft launch page: {$launch}");
        }
        $client = new self($s[1], $g[1], $launch);
        $client->page = $html;

        return $client;
    }

    /** @return array<string, mixed> the init reply */
    public function open(): array
    {
        $this->init = $this->call('init');
        if (! isset($this->init['BetArray'], $this->init['Credit'], $this->init['Denominations'])) {
            throw new RuntimeException('Igrosoft init: '.mb_strimwidth((string) json_encode($this->init), 0, 300));
        }
        // fun credits only: Betboy's demo hands every launch 100 credits and no currency
        if (trim((string) ($this->init['Currency'] ?? '')) !== '') {
            throw new RuntimeException("Igrosoft launch in currency {$this->init['Currency']}, not a demo — refusing to stake real money.");
        }
        $this->credit = (int) $this->init['Credit'];

        return $this->init;
    }

    public function credit(): int
    {
        return $this->credit;
    }

    /** Lines a round is recorded on: every line the game has. */
    public function lines(): int
    {
        return max(1, (int) ($this->init['LastLines'] ?? 9));
    }

    /**
     * One whole round at 1 credit a line on every line, collected.
     *
     * @return array{start_credit: int, win: int, steps: list<array{cmd: string, req: string, reply: string}>}
     */
    public function round(): array
    {
        $start = $this->credit;
        $denom = (int) array_key_first((array) $this->init['Denominations']);
        $args = ['Denom' => $denom, 'Bet' => (int) $this->init['BetArray'][0], 'Lines' => $this->lines()];
        [$reply, $raw, $req] = $this->exchange('start', $args);
        if (! isset($reply['Credit'], $reply['TotalBet'])) {
            throw new RuntimeException('Igrosoft start: '.mb_strimwidth($raw, 0, 300));
        }
        $steps = [['cmd' => 'start', 'req' => $req, 'reply' => $raw]];
        if (! empty($reply['NeedBonus2'])) {
            [$super, $sraw, $sreq] = $this->exchange($this->superCommand(), ['super' => 0]);
            if ($super === []) {
                throw new RuntimeException('Igrosoft super game: '.mb_strimwidth($sraw, 0, 300));
            }
            $steps[] = ['cmd' => $this->superCommand(), 'req' => $sreq, 'reply' => $sraw];
        }
        $finish = $this->call('finish');
        if (! isset($finish['Credit'])) {
            throw new RuntimeException('Igrosoft finish: '.mb_strimwidth((string) json_encode($finish), 0, 300));
        }
        $this->credit = (int) $finish['Credit'];

        return ['start_credit' => $start, 'win' => $this->credit - $start + (int) $reply['TotalBet'], 'steps' => $steps];
    }

    /** The command the client sends a super-game pick with (Crazy Monkey 2: `super`, Garage: `open`, else `meta`). */
    public function superCommand(): string
    {
        return match ($this->game) {
            'cm2' => 'super',
            'gg' => 'open',
            default => 'meta',
        };
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function call(string $cmd, array $args = []): array
    {
        return $this->exchange($cmd, $args)[0];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{0: array<string, mixed>, 1: string, 2: string} reply, raw reply, raw request
     */
    private function exchange(string $cmd, array $args = []): array
    {
        $req = (string) json_encode(['req-id' => $this->req++, 'tid' => 0] + $args);
        $raw = (string) $this->http->post($this->server.$this->game.'//'.$cmd, ['body' => $req])->getBody();

        return [(array) (json_decode($raw, true) ?? []), $raw, $req];
    }
}
