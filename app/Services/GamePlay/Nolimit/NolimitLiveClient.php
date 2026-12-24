<?php

namespace App\Services\GamePlay\Nolimit;

use App\Services\GamePlay\Support\WebSocketClient;
use GuzzleHttp\Client;
use RuntimeException;

/**
 * A bare client for Nolimit City's game server as Betboy runs it, used at import
 * time to read a game's setup and record whole rounds for its outcome library.
 * Fun credits only: Betboy's DEMO launches (100.00).
 *
 * Betboy's launch page names the server (window.SESSION) and the game
 * (`location.search2`). Wire:
 *
 *   POST {SESSION}/socket.php {action: open_game, gameCodeString: <game>@desktop, …}
 *     → {url: wss://…/nl/ws/<game>, key}: the socket is <url>?data=<key>
 *   out {type, content, protocol, data, id}, scrambled ({@see Rc4}); in: plain JSON
 *     type init: bets (betLevels), bought features (game.featureBuyTimesBetValue)
 *     type normal, content {type: normalBet, bet: "0.20", playerInteraction}
 *                          {type: featureBet, bet, featureName} a bought feature, or a boosted spin
 *                          {type: zeroBet, bet: 0, playerInteraction} the round's next step,
 *                            until game.nextMode is NORMAL
 *
 * Where the player chooses ({@see choices}) a zeroBet carries {selectedIndex}.
 * A bet the balance does not cover gets no reply at all. Money is decimal; the
 * replies in the middle of a round have no balance.
 */
class NolimitLiveClient
{
    /** Betboy's launch page */
    public string $page = '';

    public string $gameId = '';

    /** When the session was launched (it lives half an hour) */
    public int $launchedAt = 0;

    /** The init reply @var array<string, mixed> */
    public array $setup = [];

    /** Bought feature (or boosted bet) => its price in bets. @var array<string, float> */
    public array $modes = [];

    /** The bet rounds are played at, cents (null: the smallest) */
    public ?int $betLevel = null;

    /** At a choice, the option to take; null: one at random */
    public ?int $choose = null;

    private int $balance = 0;

    private int $sent = 0;

    private string $key = '';

    private ?WebSocketClient $socket = null;

    private function __construct(private readonly string $session) {}

    public static function fromPage(string $html): self
    {
        if (! preg_match('#window\.SESSION\s*=\s*[\'"]([^\'"]+)#', $html, $s) || ! preg_match('#location\.search2\s*=\s*[\'"]\?game=([\w-]+)&#', $html, $g)) {
            throw new RuntimeException('Not a Nolimit City launch page: '.mb_strimwidth($html, 0, 300));
        }
        $client = new self(rtrim($s[1], '/'));
        $client->page = $html;
        $client->gameId = $g[1];

        return $client;
    }

    /** @return array<string, mixed> the init reply */
    public function open(): array
    {
        $http = new Client(['timeout' => 45, 'headers' => ['User-Agent' => 'Mozilla/5.0']]);
        $s = (array) json_decode((string) $http->post("{$this->session}/socket.php", ['form_params' => [
            'action' => 'open_game', 'clientString' => 'OPERATOR', 'language' => 'en', 'gameCodeString' => "{$this->gameId}@desktop", 'tokenString' => '123',
        ]])->getBody(), true);
        if (empty($s['url'])) {
            throw new RuntimeException("{$this->gameId}: no socket for the session");
        }
        $this->key = (string) $s['key'];
        $this->socket = new WebSocketClient($s['url'].'?data='.$this->key);
        $this->socket->connect();
        $reply = $this->call('init', ['type' => 'init']);
        for ($n = 0; ($reply['game']['nextMode'] ?? 'NORMAL') !== 'NORMAL' && $n < 500; $n++) {   // left in the middle of a round
            $reply = $this->next((array) $reply['game'])[1];
        }
        if ($n > 0) {
            $reply = $this->call('init', ['type' => 'init']);
        }
        $this->setup = $reply;
        foreach ((array) ($reply['game']['featureBuyTimesBetValue'] ?? []) as $f) {
            $this->modes[(string) $f['name']] = (float) $f['price'];
        }

        return $reply;
    }

    public function balance(): int
    {
        return $this->balance;
    }

    public function bet(): int
    {
        return $this->betLevel ?? min(self::levels($this->setup));
    }

    public function stake(string $mode = ''): int
    {
        return (int) round($this->bet() * ($mode === '' ? 1 : ($this->modes[$mode] ?? throw new RuntimeException("no bought feature '{$mode}'"))));
    }

    /** @param array<string, mixed> $setup @return list<int> the bets, cents */
    public static function levels(array $setup): array
    {
        return array_map(fn ($b) => (int) round((float) $b * 100), array_values((array) $setup['betLevels']['betLevels']));
    }

    /**
     * The options open where a round stands: free spins to pick (Deadwood's
     * Hunter or Gunslinger, Infectious 5's), San Quentin 2's bonus to start (1)
     * or gamble up (2). [] when it just goes on.
     *
     * @param  array<string, mixed>  $game  a reply's `game`
     * @return list<int>
     */
    public static function choices(array $game): array
    {
        return in_array($game['nextMode'] ?? '', ['FREESPIN_PICK', 'FREESPIN_SETUP1'], true) ? [1, 2] : [];
    }

    /**
     * One whole round.
     *
     * @return array{bet: int, win: int, feature: bool, steps: list<array{cmd: string, req: string, reply: string}>}
     */
    public function round(string $mode = ''): array
    {
        $bet = number_format($this->bet() / 100, 2, '.', '');
        $before = $this->balance;
        $stake = $this->stake($mode);
        $q = $mode === '' ? ['type' => 'normalBet', 'bet' => $bet, 'playerInteraction' => (object) []]
            : ['type' => 'featureBet', 'bet' => $bet, 'featureName' => $mode, 'playerInteraction' => ['featureName' => $mode]];
        $reply = $this->call('normal', $q);
        $steps = [self::step('spin', $q, $reply)];
        for ($n = 0; $reply['game']['nextMode'] !== 'NORMAL'; $n++) {
            if ($n > 1500) {
                throw new RuntimeException("{$this->gameId}: a round that does not end ({$reply['game']['nextMode']})");
            }
            [$q, $reply, $cmd] = $this->next((array) $reply['game']);
            $steps[] = self::step($cmd, $q, $reply);
        }
        if (! isset($reply['balance'])) {
            throw new RuntimeException("{$this->gameId}: a round over without a balance");
        }
        $win = self::won(array_map(fn (array $s) => (array) json_decode($s['reply'], true)['game'], $steps));
        if ($this->balance !== $before - $stake + $win) {
            throw new RuntimeException("{$this->gameId}: a round of {$stake} won {$win}, the balance went {$before} → {$this->balance}");
        }

        return ['bet' => $stake, 'win' => $win, 'feature' => $mode !== '' || self::isFeature($steps), 'steps' => $steps];
    }

    /**
     * What a round pays, cents: its running total at the end, and before it what
     * the spin had won where the total starts again with the free spins (Serial).
     * Fire in the Hole and Road Rage only leave it out while a bonus starts: it is
     * back in the total later, more than that reply's own win.
     *
     * @param  list<array<string, mixed>>  $games  its replies' `game`, in order
     */
    public static function won(array $games): int
    {
        $banked = $total = $left = 0;
        foreach ($games as $g) {
            $now = (int) round((float) ($g['accumulatedRoundWin'] ?? 0) * 100);
            $spin = (int) round((float) ($g['totalSpinWinnings'] ?? 0) * 100);
            if ($now < $total || ($now === 0 && $spin > 0 && ($g['nextMode'] ?? '') === 'FREESPIN' && ! str_contains((string) ($g['mode'] ?? ''), 'FREESPIN'))) {
                $left = max($total, $spin);
                $banked += $left;
            } elseif ($left > 0 && abs($now - $total - $spin - $left) <= 1) {   // (a cent: each is rounded)
                $banked -= $left;
                $left = 0;
            }
            $total = $now;
        }

        return $banked + $total;
    }

    /** @param list<array{reply: string}> $steps */
    private static function isFeature(array $steps): bool
    {
        foreach ($steps as $s) {
            if (preg_match('#"nextMode":"(?!NORMAL)[^"]*(FREESPIN|BONUS)#', $s['reply'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The free bet a round goes on with.
     *
     * @param  array<string, mixed>  $game
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: string}
     */
    private function next(array $game): array
    {
        $options = self::choices($game);
        $q = ['type' => 'zeroBet', 'bet' => 0, 'playerInteraction' => (object) [], 'replayAndFeatureBuy' => false];
        $cmd = 'next';
        if ($options !== []) {
            $pick = in_array($this->choose, $options, true) ? $this->choose : $options[array_rand($options)];
            $q['playerInteraction'] = ['selectedIndex' => (string) $pick];
            $cmd = "pick:{$pick}";
        }

        return [$q, $this->call('normal', $q), $cmd];
    }

    /** @param array<string, mixed> $q @param array<string, mixed> $reply @return array{cmd: string, req: string, reply: string} */
    private static function step(string $cmd, array $q, array $reply): array
    {
        unset($reply['betLevels'], $reply['messages'], $reply['id'], $reply['extPlayerKey']);   // the same on every reply: put back when served

        return ['cmd' => $cmd, 'req' => (string) json_encode($q), 'reply' => (string) json_encode($reply, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)];
    }

    /** @param array<string, mixed> $content @return array<string, mixed> */
    private function call(string $type, array $content): array
    {
        $message = ['type' => $type, 'content' => $content, 'protocol' => '@nolimit/game-communication@0.1.49', 'data' => (object) [], 'id' => 'a1-'.$this->sent++];
        $this->socket->send(Rc4::encrypt($this->key, (string) json_encode($message)));
        $body = $this->socket->receive();
        $reply = json_decode($body, true);
        if (! is_array($reply) || ! isset($reply['game'])) {
            throw new RuntimeException("{$this->gameId} {$content['type']}: ".mb_strimwidth($body, 0, 200));
        }
        if (isset($reply['balance'])) {
            $this->balance = (int) round((float) $reply['balance'] * 100);
        }

        return $reply;
    }
}
