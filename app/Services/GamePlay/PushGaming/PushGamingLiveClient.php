<?php

namespace App\Services\GamePlay\PushGaming;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\TransferException;
use RuntimeException;

/**
 * A bare client for Push Gaming's game server as Betboy runs it (an emulator,
 * `skvCore/WebEngine.php?/<path>`), used at import time to read a game's setup
 * and record whole rounds for its outcome library. Fun credits only: Betboy's
 * DEMO launches (10000 cents).
 *
 * Betboy's launch page frames the client (`static.joker-entry.link/pg/<game>/
 * client/index.html?REQUESTURL=…`). Wire — JSON over HTTP on REQUESTURL:
 *
 *   GET /config, POST /sessions, GET /settings (bets, featured buys and their
 *   cost in %), GET /plays/latest (the last round; a fresh session: a losing grid)
 *   POST /actions-v2 {action: spin, bet}        a whole round in one action
 *   POST /actions-v2 {action: buy-feature, bet} older games' one bought feature
 *   POST /actions-v2/buy-feature {featureId, bet}   a feature by name (ante bets too)
 *   POST /actions-v2 {action: choice, option}   what a round waits for (`endOfPlay` false):
 *                                               Big Bamboo's gamble, Dinopolis' cards
 *   PUT /actions/<id>                           acks a winning round: the balance with its win
 *
 * Money is cents. A reply lists every action of its play so far; a round's
 * steps keep the one action each added. walletBalance is the balance after the
 * bet: the win is on it from the next call on.
 */
class PushGamingLiveClient
{
    /** Bought features by name, and their prices in bets, of a game whose settings do not list them (its client knows). */
    private const array UNLISTED = ['bigbamboo_pg' => ['mid-free-spins' => 99.0, 'high-free-spins' => 179.0, 'super-free-spins' => 608.0, 'random-free-spins' => 300.0],
        'fatrabbit1_pg' => ['buy' => 80.0], 'dinopolis_pg' => ['buy' => 95.0], 'jamminjars_pg' => ['buy' => 84.0], 'fatsanta_pg' => ['buy' => 80.0]];

    /** Choices made at random when recording */
    private const int MAX_CHOICES = 60;

    private Client $http;

    /** Betboy's launch page */
    public string $page = '';

    public string $gameId = '';

    /** When the session was launched (it lives half an hour) */
    public int $launchedAt = 0;

    /** The replies a client opens on @var array{config: array<string, mixed>, session: array<string, mixed>, settings: array<string, mixed>, latest: array<string, mixed>} */
    public array $setup = ['config' => [], 'session' => [], 'settings' => [], 'latest' => []];

    /** Bought feature (or ante bet) => its price in bets; '' not listed. @var array<string, float> */
    public array $modes = [];

    private int $balance = 0;

    /** The bet level rounds are played at, cents (null: the smallest) */
    public ?int $betLevel = null;

    /** At a choice, the option to take; null: one at random */
    public ?int $choose = null;

    public function __construct(public readonly string $server)
    {
        $this->http = new Client(['timeout' => 60, 'http_errors' => false, 'headers' => [
            'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36',
        ]]);
    }

    public static function fromPage(string $html): self
    {
        if (! preg_match('#<iframe[^>]+src="([^"]+/pg/([\w-]+)/client/index\.html\?[^"]+)"#', $html, $m)
            || ! preg_match('#REQUESTURL=(\S+?)&MESHURL=#', html_entity_decode($m[1]), $r)) {
            throw new RuntimeException('Not a Push Gaming launch page: '.mb_strimwidth($html, 0, 300));
        }
        $client = new self($r[1]);
        $client->page = $html;
        $client->gameId = $m[2];

        return $client;
    }

    /** @return array{config: array<string, mixed>, session: array<string, mixed>, settings: array<string, mixed>, latest: array<string, mixed>} */
    public function open(): array
    {
        $this->setup = [
            'config' => $this->call('GET', '/config'),
            'session' => $this->call('POST', '/sessions', []),
            'settings' => $this->call('GET', '/settings'),
            'latest' => $this->call('GET', '/plays/latest'),
        ];
        $this->balance = (int) ($this->setup['session']['wallet']['balance'] ?? 0);
        foreach ((array) ($this->setup['settings']['availableFeatures'] ?? []) as $f) {
            $this->modes[(string) $f['featureId']] = $f['featureCostMultiplier'] / 100;
        }

        return $this->setup;
    }

    /**
     * The price of the one feature a game sells without listing it in its
     * settings (`buy-feature`), learnt by buying it.
     *
     * @return array<string, float>
     */
    public function learnModes(): array
    {
        if ($this->modes !== [] || ! in_array('buy-feature', $this->available(), true)) {
            return $this->modes;
        }
        if (isset(self::UNLISTED[$this->gameId])) {
            return $this->modes = self::UNLISTED[$this->gameId];
        }
        $before = $this->balance;
        [$path, $body] = $this->request('buy', $this->bet());
        $action = $this->last($this->call('POST', $path, $body));   // throws when the credits do not cover it
        $price = ($before - (int) $action['walletData']['walletBalance']) / $this->bet();
        if ($price > 2) {
            $this->modes['buy'] = $price;
        }
        $this->finish($action);

        return $this->modes;
    }

    /**
     * The /plays/latest reply of a session nothing was played on: the round a
     * client opens on, shown without playing it. On a session already played, made of a losing spin.
     *
     * @return array<string, mixed>
     */
    public function opening(): array
    {
        $action = $this->last($this->setup['latest']);
        for ($n = 0; (int) $action['actionId'] !== 0; $n++) {
            $action = (array) json_decode($this->round()['steps'][0]['reply'], true);
            if ((int) $action['cumulativeWin'] === 0 && count(self::steps($action)) === 1 && self::cars($action) === [] && $action['endOfPlay']) {
                unset($action['actionName'], $action['hivePlayId'], $action['seed']);
                $action = ['actionId' => 0, 'playId' => 0, 'prevActionId' => 0, 'actionComplete' => true, 'endOfPlay' => false] + $action;
            } elseif ($n > 100) {
                throw new RuntimeException("{$this->gameId}: no losing spin in 100");
            }
        }

        return ['actions' => [$action]];
    }

    /** @return list<string> */
    private function available(): array
    {
        $actions = (array) ($this->setup['latest']['actions'] ?? []);

        return (array) (end($actions)['availableActions'] ?? []);
    }

    public function balance(): int
    {
        return $this->balance;
    }

    public function bet(): int
    {
        return $this->betLevel ?? (int) min((array) $this->setup['settings']['allowedBets']);
    }

    public function stake(string $mode = ''): int
    {
        return (int) round($this->bet() * ($mode === '' ? 1 : ($this->modes[$mode] ?? throw new RuntimeException("no bought feature '{$mode}'"))));
    }

    /** What the client sends for a spin, or a bought feature. @return array{0: string, 1: array<string, mixed>} */
    private function request(string $mode, int $bet): array
    {
        return match (true) {
            $mode === '' && in_array('mm-spin', $this->available(), true) => ['/actions-v2', ['action' => 'mm-spin', 'bet' => $bet, 'gambleEnabled' => false, 'minimumGambleMultiplier' => 5]],
            $mode === '' => ['/actions-v2', ['action' => 'spin', 'bet' => $bet]],
            // (asked for the other way, Dinopolis plays a plain spin)
            $mode === 'buy' && $this->gameId === 'dinopolis_pg' => ['/actions-v2/buy-feature', ['featureId' => 'free-spins', 'bet' => $bet]],
            $mode === 'buy' => ['/actions-v2', ['action' => 'buy-feature', 'bet' => $bet]],
            default => ['/actions-v2/buy-feature', ['featureId' => $mode, 'bet' => $bet]],
        };
    }

    /**
     * One whole round: a spin (or a bought feature), and a random option at each
     * choice it waits for. Mad Cars: on until no car is left on the reels.
     *
     * @return array{bet: int, win: int, feature: bool, steps: list<array{cmd: string, req: string, reply: string}>, level: bool}
     */
    public function round(string $mode = ''): array
    {
        $steps = [];
        $bet = $win = 0;
        $feature = $mode !== '';
        do {
            $before = $this->balance;
            [$path, $body] = $this->request($mode, $this->bet());
            $action = $this->last($this->call('POST', $path, $body));
            $steps[] = ['cmd' => 'spin', 'req' => (string) json_encode($body), 'reply' => $this->json($action)];
            $cost = $before - (int) $action['walletData']['walletBalance'];
            $bet += $cost;
            if ($cost !== $this->stake($mode)) {
                throw new RuntimeException("{$this->gameId}: a round cost {$cost}, not {$this->stake($mode)}");
            }
            foreach ($this->finish($action) as $step) {
                $steps[] = $step;
            }
            $last = (array) json_decode($steps[count($steps) - 1]['reply'], true);
            $win += (int) $last['cumulativeWin'];
            $feature = $feature || self::isFeature($last) || count($steps) > 1 && $steps[1]['cmd'] !== 'spin';
            $riding = $mode === '' && ! empty(self::cars($last));
            if ($riding && $this->balance < $this->stake()) {
                throw new RuntimeException("{$this->gameId}: out of fun credits with a car on the reels");
            }
        } while ($riding);
        $state = (array) ($last['state'] ?? []);

        return ['bet' => $bet, 'win' => $win, 'feature' => $feature, 'steps' => $steps,
            'level' => ($state['gigaJarLevelBeforeAction']['level'] ?? null) !== ($state['gigaJarLevelAfterAction']['level'] ?? null)];
    }

    /**
     * Take a random option while a round waits for one, and settle the balance.
     *
     * @param  array<string, mixed>  $action
     * @return list<array{cmd: string, req: string, reply: string}>
     */
    private function finish(array $action): array
    {
        $steps = [];
        while (! $action['endOfPlay'] && ($action['availableActions'][0] ?? '') === 'choice') {
            if (count($steps) >= self::MAX_CHOICES) {
                throw new RuntimeException("{$this->gameId}: a round that never ends");
            }
            $options = self::options($action);
            $option = $this->choose !== null && in_array($this->choose, $options, true) ? $this->choose : $options[array_rand($options)];
            $body = ['action' => 'choice', 'option' => $option];
            $action = $this->last($this->call('POST', '/actions-v2', $body));
            $steps[] = ['cmd' => "choice:{$option}", 'req' => (string) json_encode($body), 'reply' => $this->json($action)];
        }
        $this->balance = (int) $action['walletData']['walletBalance'] + (int) $action['cumulativeWin'];
        if ($steps !== []) {
            // (the emulator does not always pay what a lost gamble leaves showing)
            $this->balance = (int) $this->last($this->call('PUT', '/actions/'.(int) $action['actionId'], []))['walletData']['walletBalance'];
        }

        return $steps;
    }

    /**
     * The options at the choice an action ends on: the cards not picked yet
     * (Dinopolis' `canPick`; all four when it deals new ones), collect or gamble.
     *
     * @param  array<string, mixed>  $action
     * @return list<int>
     */
    public static function options(array $action): array
    {
        $steps = self::steps($action);
        $step = (array) end($steps);
        if (isset($step['gamblingVariant']) || isset($step['gambleOption'])) {
            return [0, 1];
        }

        return (int) ($step['picksRemaining'] ?? 0) > 0 ? array_keys(array_filter((array) $step['canPick'])) : [0, 1, 2, 3];
    }

    /** An action's steps (The Big Bamboo Book: `data`). @param array<string, mixed> $action @return list<array<string, mixed>> */
    public static function steps(array $action): array
    {
        return array_values((array) ($action['steps'] ?? $action['data'] ?? []));
    }

    /** The cars a spin left on the reels (Mad Cars), as the client keeps them per bet. @param array<string, mixed> $action @return list<array<string, mixed>> */
    public static function cars(array $action): array
    {
        return array_values((array) ($action['lastStepStates'][0]['cars'] ?? []));
    }

    /** @param array<string, mixed> $action */
    private static function isFeature(array $action): bool
    {
        foreach (self::steps($action) as $s) {
            if (! str_starts_with(strtolower(str_replace('_', '-', (string) ($s['gameMode'] ?? 'base-game'))), 'base')) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $reply @return array<string, mixed> */
    private function last(array $reply): array
    {
        $actions = (array) ($reply['actions'] ?? []);

        $action = $actions === [] ? throw new RuntimeException('unknown reply: '.mb_strimwidth((string) json_encode($reply), 0, 400)) : (array) end($actions);
        if ($this->gameId === 'heartshighway_pg' && ($action['endOfPlay'] ?? false)) {
            // a round without its mini game says it won nothing, though its steps' win is paid
            $steps = self::steps($action);
            $action['cumulativeWin'] = (int) (((array) end($steps))['cumulativeWin'] ?? $action['cumulativeWin']);
        }

        return $action;
    }

    private function json(mixed $v): string
    {
        return (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @param array<string, mixed>|null $body @return array<string, mixed> */
    private function call(string $method, string $path, ?array $body = null): array
    {
        for ($try = 0; ; $try++) {
            try {
                $reply = $this->raw($method, $path, $body);
            } catch (TransferException $e) {
                // (a spin asked again would be another spin: its round is dropped)
                if ($try >= 2 || $method === 'POST') {
                    throw new RuntimeException("Push Gaming {$path}: ".$e->getMessage());
                }
                sleep(2);

                continue;
            }
            if ($reply === []) {
                throw new RuntimeException("Push Gaming {$path}: not JSON");
            }

            return $reply;
        }
    }

    /** @param array<string, mixed>|null $body @return array<string, mixed> */
    private function raw(string $method, string $path, ?array $body = null): array
    {
        $r = $this->http->request($method, $this->server.$path, $body === null ? [] : ['json' => (object) $body]);

        return (array) json_decode((string) $r->getBody(), true);
    }
}
