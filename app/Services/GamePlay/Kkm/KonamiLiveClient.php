<?php

namespace App\Services\GamePlay\Kkm;

use App\Services\GamePlay\Support\WebSocketClient;
use RuntimeException;

/**
 * A bare client for Konami's game server as Betboy runs it, used at import
 * time to read a game's setup and record whole rounds for its outcome
 * library. Fun credits only: Betboy's DEMO launches (a per-launch host).
 *
 * Wire: Socket.IO 2 (Engine.IO 3) over a WebSocket at `wss://<host>/knm/ws/`,
 * namespace `/game`, events `42/game,["<event>",{…}]`:
 *
 *   open {engine, game, playerid}   → open (bet setup, paytable, credits), reels
 *   spin {denom, lines, bet, feature_cost}
 *                                   → spin: the base spin; `bonuses` names the
 *                                     features it triggered
 *   feature {name, action: begin}   → feature (begin)
 *   feature {name: choose_math, action: choose, index}   a pick some games
 *                                     ask for first (spins_aquired 0)
 *   feature {name, action: spin}    → feature (spin) … while `spins` > 0
 *   feature {name, action: finish}  → feature (finish)
 */
class KonamiLiveClient
{
    private ?WebSocketClient $ws = null;

    private int $credits = 0;

    /** What a spin at spinArgs() costs, as the server charged it (`_cost`) — not always lines + feature cost (Heart of Romance: 45 for 60 lines) */
    private ?int $cost = null;

    /** @var array<string, mixed> */
    public array $open = [];

    /** @var array<mixed> the `reels` event after open */
    public array $reels = [];

    /** Betboy's launch page (the client itself) */
    public string $page = '';

    /** @var list<string> frames of the current exchange, for errors */
    private array $log = [];

    public function __construct(public readonly string $host, public readonly string $game, public readonly string $player) {}

    public static function fromPage(string $launch, string $html): self
    {
        if (! preg_match('#data-game="(\w+)"#', $html, $g) || ! str_contains($html, "SOCKETPATH = '/knm/ws'")) {
            throw new RuntimeException("Not a Konami launch page: {$launch}");
        }
        $player = preg_match("#search2 = '\\?playerid=([^']*)'#", $html, $p) ? $p[1] : '';
        $client = new self((string) parse_url($launch, PHP_URL_HOST), $g[1], $player);
        $client->page = $html;

        return $client;
    }

    /** @return array<string, mixed> the open reply */
    public function open(): array
    {
        $this->ws = new WebSocketClient("wss://{$this->host}/knm/ws/?EIO=3&transport=websocket", "https://{$this->host}", 45);
        $this->ws->connect();
        $this->frame();                       // 0{sid…}
        $this->ws->send('40/game');
        $this->open = $this->call('open', ['engine' => 'slot', 'game' => $this->game, 'playerid' => $this->player])[0];
        if (! isset($this->open['bet']['bets'], $this->open['credits'])) {
            throw new RuntimeException('Konami open: '.mb_strimwidth((string) json_encode($this->open), 0, 300));
        }
        $this->credits = (int) $this->open['credits'];

        return $this->open;
    }

    public function close(): void
    {
        $this->ws?->close();
    }

    public function balance(): int
    {
        return $this->credits;
    }

    /** @return array<string, mixed> the spin request a round is recorded at: the smallest bet on every line */
    public function spinArgs(): array
    {
        $bet = (array) $this->open['bet'];
        $args = ['denom' => (int) min((array) $bet['denoms']), 'lines' => (int) max((array) $bet['lines']), 'bet' => (int) min((array) $bet['bets'])];
        if (isset($this->open['xtra_reward']['cost'])) {
            $args['feature_cost'] = (int) $this->open['xtra_reward']['cost'];
        }

        return $args;
    }

    /** Credits a round costs at spinArgs(): as charged, once a spin has shown it. */
    public function stake(string $mode = ''): int
    {
        if ($this->cost !== null) {
            return $this->cost;
        }
        $a = $this->spinArgs();

        return ($a['lines'] + ($a['feature_cost'] ?? 0)) * $a['bet'];
    }

    /**
     * One whole round: the spin, then every feature it triggers, played to the
     * end (picks at random).
     *
     * @return array{bet: int, win: int, feature: bool, steps: list<array{cmd: string, req: string, reply: string}>}
     */
    public function round(string $mode = ''): array
    {
        $this->log = [];
        $before = $this->credits;
        $steps = [];
        [$spin, $req, $raw] = $this->call('spin', $this->spinArgs());
        if (! isset($spin['matrix'], $spin['credits'])) {
            throw new RuntimeException('Konami spin: '.mb_strimwidth($raw, 0, 400));
        }
        if (! isset($spin['_cost']) || ($this->cost !== null && (int) $spin['_cost'] !== $this->cost)) {
            throw new RuntimeException('unknown reply: spin cost '.($spin['_cost'] ?? '?').', was '.($this->cost ?? '?').': '.mb_strimwidth($raw, 0, 300));
        }
        $this->cost = (int) $spin['_cost'];
        $steps[] = ['cmd' => 'spin', 'req' => $req, 'reply' => $raw];
        $last = $spin;
        $queue = array_values((array) ($spin['bonuses'] ?? []));
        for ($guard = 0; $queue !== [] && $guard < 20; $guard++) {
            $name = (string) array_shift($queue);
            [$f, $req, $raw] = $this->call('feature', ['name' => $name, 'action' => 'begin'], 'feature');
            $steps[] = ['cmd' => 'feature', 'req' => $req, 'reply' => $raw];
            if (($f['action'] ?? '') !== 'begin') {
                throw new RuntimeException("unknown reply to {$name} begin: ".mb_strimwidth($raw, 0, 600));
            }
            if (($f['picked'] ?? null) === false) {   // "justice": the prize or the free games — the free games (a pick is served from them)
                [$f, $req, $raw] = $this->call('feature', ['name' => $name, 'action' => 'chooseFree'], 'feature');
                $steps[] = ['cmd' => 'feature', 'req' => $req, 'reply' => $raw];
                if (($f['action'] ?? '') !== 'chooseFree') {
                    throw new RuntimeException('unknown reply to chooseFree: '.mb_strimwidth($raw, 0, 600));
                }
            } elseif (($f['spins_aquired'] ?? null) === 0 && ($f['spins'] ?? null) === 0) {   // a pick first (choose_math)
                [$f, $req, $raw] = $this->call('feature', ['name' => 'choose_math', 'action' => 'choose', 'index' => $this->chooseIndex($mode)], 'feature');
                $steps[] = ['cmd' => 'feature', 'req' => $req, 'reply' => $raw];
                if (($f['action'] ?? '') !== 'choose') {
                    throw new RuntimeException("unknown reply to choose: ".mb_strimwidth($raw, 0, 600));
                }
            }
            for ($n = 0; $n < 500; $n++) {
                [$f, $req, $raw] = $this->call('feature', ['name' => $name, 'action' => 'spin'], 'feature');
                $steps[] = ['cmd' => 'feature', 'req' => $req, 'reply' => $raw];
                if (($f['action'] ?? '') !== 'spin') {
                    throw new RuntimeException("unknown reply to {$name} spin: ".mb_strimwidth($raw, 0, 600));
                }
                $last = $f;
                foreach ((array) ($f['bonuses'] ?? []) as $more) {
                    if ($more !== $name) {
                        $queue[] = $more;
                    }
                }
                if ((int) ($f['spins'] ?? $f['state']['spins'] ?? 0) <= 0) {
                    if ((int) ($f['additionalFeature'] ?? 0) <= 0) {
                        break;
                    }
                    // Destiny of Athena: another pick, more free games, before the finish
                    [$f, $req, $raw] = $this->call('feature', ['name' => $name, 'action' => 'choose', 'index' => random_int(0, 2)], 'feature');
                    $steps[] = ['cmd' => 'feature', 'req' => $req, 'reply' => $raw];
                    if (($f['action'] ?? '') !== 'choose') {
                        throw new RuntimeException('unknown reply to the additional choose: '.mb_strimwidth($raw, 0, 600));
                    }
                }
            }
            [$f, $req, $raw] = $this->call('feature', ['name' => $name, 'action' => 'finish'], 'feature');
            $steps[] = ['cmd' => 'feature', 'req' => $req, 'reply' => $raw];
            $last = $f;
        }
        $this->credits = (int) ($last['credits'] ?? $this->credits);
        if (count($steps) > 1) {
            // a feature's round: the server's balance (a fresh open) must be what its finish showed —
            // or the round went on past what was played (a step the recorder doesn't know)
            [$o] = $this->call('open', ['engine' => 'slot', 'game' => $this->game, 'playerid' => $this->player]);
            if ((int) ($o['credits'] ?? -1) !== $this->credits) {
                throw new RuntimeException("unknown reply: the round's finish shows {$this->credits} credits, the server has ".($o['credits'] ?? '?').': '.mb_strimwidth($raw, 0, 400));
            }
        }

        return ['bet' => $this->stake(), 'win' => $this->credits - $before + $this->stake(), 'feature' => count($steps) > 1, 'steps' => $steps];
    }

    /** How many free-game choices a game's choose_math offers (Heart of Romance: 20, 10, mystery, 5, 3 games). */
    public static function choices(string $game): int
    {
        return ['heartofromance_knm_html' => 5][$game] ?? 3;
    }

    /** A choice to record: at random — or, filling the decision pool, one still short of recordings. */
    private function chooseIndex(string $mode): int
    {
        $n = self::choices($this->game);
        if ($mode === 'pool') {
            $have = \App\Console\Commands\Kkm\KonamiSampleCommand::freeGameChoices($this->game);
            $short = array_values(array_filter(range(0, $n - 1), fn (int $i) => ($have[$i] ?? 0) < \App\Console\Commands\Kkm\KonamiSampleCommand::POOL_EACH));
            if ($short !== []) {
                return $short[array_rand($short)];
            }
        }

        return random_int(0, $n - 1);
    }

    /**
     * Emit `$event` and wait for its reply (the same event, or `$reply`).
     *
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, mixed>, 1: string, 2: string} reply, the request, the raw reply
     */
    private function call(string $event, array $data, ?string $reply = null): array
    {
        $req = (string) json_encode([$event, $data]);
        $this->ws->send('42/game,'.$req);
        $this->log[] = '> '.$req;
        for ($i = 0; $i < 50; $i++) {
            $f = $this->frame();
            if (! str_starts_with($f, '42/game,')) {
                continue;
            }
            $a = json_decode(substr($f, 8), true);
            if (! is_array($a) || ! isset($a[0])) {
                continue;
            }
            if ($a[0] === 'reels') {
                $this->reels = (array) ($a[1] ?? []);

                continue;
            }
            if ($a[0] === ($reply ?? $event)) {
                return [(array) ($a[1] ?? []), $req, (string) json_encode($a[1] ?? [])];
            }
            if (in_array($a[0], ['error', 'fatal', 'notice'], true)) {
                throw new RuntimeException("Konami {$a[0]} after {$req}: ".mb_strimwidth($f, 0, 400));
            }
            throw new RuntimeException("unknown reply event {$a[0]} after {$req}: ".mb_strimwidth($f, 0, 600));
        }
        throw new RuntimeException("Konami: no reply to {$req}");
    }

    /** The next Socket.IO frame (pings answered). */
    private function frame(): string
    {
        while (true) {
            $f = $this->ws->receive();
            if ($f === '2') {
                $this->ws->send('3');

                continue;
            }
            if ($f === '3' || $f === '40' || $f === '40/game') {
                continue;
            }
            $this->log[] = '< '.mb_strimwidth($f, 0, 300);

            return $f;
        }
    }
}
