<?php

namespace App\Services\GamePlay\Kkm;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * A bare client for Konami's "All Aboard" (OGS) game server as Betboy runs it,
 * used at import time to read a game's setup and record whole rounds for its
 * outcome library. Fun credits only (Betboy's DEMO launches, 10000 credits).
 *
 * Wire: JSON POSTed (as text/plain) to `window.ENDPOINT` + command
 * (`https://<host>/skvCore/WebEngine.php?initialize`):
 *
 *   initialize {gameid, session}               setup: bet_levels, denoms, lines, reel strips,
 *                                              progressive, balance (credits; denom 1 = a cent)
 *   play {bet, denom, event, gameid, session}  bet and denom are indexes into bet_levels / denoms;
 *                                              event: always `spin` — the server plays a feature
 *                                              (state all_aboard, freespin) on while its spins last
 */
class KonamiOgsLiveClient
{
    /** @var array<string, mixed> */
    public array $init = [];

    public string $page = '';

    private int $balance = 0;

    public function __construct(public readonly string $endpoint, public readonly string $game, public readonly string $session, public readonly string $launch) {}

    public static function fromPage(string $launch, string $html): self
    {
        if (! preg_match('#window\.ENDPOINT = "(https://[^"]+\?)"#', $html, $e) || ! preg_match('#search2 = "\?session=(\w+)&gameid=(\w+)"#', $html, $s)) {
            throw new RuntimeException('Not an All Aboard launch page');
        }
        $client = new self($e[1], $s[2], $s[1], $launch);
        $client->page = $html;

        return $client;
    }

    /** @return array<string, mixed> */
    public function open(): array
    {
        $this->init = $this->call('initialize', ['gameid' => $this->game, 'session' => $this->session]);
        if (! isset($this->init['balance'], $this->init['bet_levels'], $this->init['denoms'])) {
            throw new RuntimeException('All Aboard initialize: '.mb_strimwidth((string) json_encode($this->init), 0, 300));
        }
        $this->balance = (int) $this->init['balance'];

        return $this->init;
    }

    public function balance(): int
    {
        return $this->balance;
    }

    /** Credits a spin costs at the smallest bet: a credit a line. */
    public function stake(string $mode = ''): int
    {
        return (int) $this->init['numLines'] * (int) $this->init['bet_levels'][0] * (int) $this->init['denoms'][0];
    }

    /**
     * One whole round: the spin, then the feature's events until it is over.
     *
     * @return array{bet: int, win: int, feature: bool, steps: list<array{cmd: string, req: string, reply: string}>}
     */
    public function round(string $mode = ''): array
    {
        $before = $this->balance;
        $steps = [];
        $event = 'spin';
        for ($n = 0; $n < 500; $n++) {
            $req = ['bet' => 0, 'denom' => 0, 'event' => $event, 'gameid' => $this->game, 'session' => $this->session];
            [$r, $raw] = $this->call('play', $req, true);
            if (! isset($r['state'], $r['finalBalance'])) {
                throw new RuntimeException("All Aboard play {$event}: ".mb_strimwidth($raw, 0, 400));
            }
            $steps[] = ['cmd' => $event, 'req' => (string) json_encode($req), 'reply' => $raw];
            if ($n === 0) {
                $first = $r;
            }
            if (! self::more($r)) {
                break;
            }
            // the client sends `spin` for every step: the server knows where the round is
        }
        $this->balance = (int) $r['finalBalance'];
        $pre = (int) ($first['preWinBalance'] ?? -1);
        if ($pre !== $before - $this->stake()) {   // the stake comes off first: else this isn't a round's start
            throw new RuntimeException("unknown reply: preWinBalance {$pre}, balance was {$before}");
        }

        return ['bet' => $this->stake(), 'win' => $this->balance - $before + $this->stake(), 'feature' => count($steps) > 1, 'steps' => $steps];
    }

    /**
     * Whether a reply leaves the round's feature going (more of its spins to come).
     *
     * @param  array<string, mixed>  $r
     */
    public static function more(array $r): bool
    {
        if (! in_array($r['state'] ?? 'base', ['base', 'all_aboard', 'freespin'], true)) {
            throw new RuntimeException('unknown reply: state '.$r['state']);
        }
        // the trigger comes back in state base: its scatter names the feature (and free games count down)
        foreach ((array) ($r['scatters'] ?? []) as $scatter) {
            if (! empty($scatter['trigger'])) {
                return true;
            }
        }

        return (int) ($r['freespins'] ?? 0) > 0 || (($r['state'] ?? '') === 'all_aboard' && (int) ($r['allAboard']['spins'] ?? 0) > 0);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|array{0: array<string, mixed>, 1: string}
     */
    private function call(string $cmd, array $body, bool $raw = false): array
    {
        $res = Http::withUserAgent('Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36')
            ->withHeaders(['Origin' => 'https://'.parse_url($this->endpoint, PHP_URL_HOST)])
            ->timeout(45)->retry(2, 2000, throw: false)
            ->withBody((string) json_encode($body), 'text/plain')->post($this->endpoint.$cmd);
        $text = $res->body();
        $reply = (array) (json_decode($text, true) ?? []);
        if (! $res->successful() || isset($reply['error']) || isset($reply['errorCode'])) {
            throw new RuntimeException("All Aboard {$cmd}: ".mb_strimwidth($text, 0, 400));
        }

        return $raw ? [$reply, $text] : $reply;
    }
}
