<?php

namespace App\Services\GamePlay\Kkm;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use RuntimeException;

/**
 * A bare client for Mascot Gaming's game server as Betboy runs it, used at
 * import time to read a game's setup and record whole rounds for its outcome
 * library. Fun credits only: Betboy's DEMO launches (`isDemo`, 10000 cents).
 *
 * Wire: JSON POSTed to `serverUrl` (`https://<host>.mascot.games/mascotGaming/spin.php`):
 *
 *   {action: init}                      setup: bets, betCoins (a spin costs bet × betCoins
 *                                       cents), paytable, riskWheels, buyin offers
 *   {action: spin, bet}                 a spin; `nextAction` says what the round wants
 *                                       next (spin: it is over; freespin, respin, bonus…)
 *   {action: <nextAction>, bet}         the round's next step, until nextAction is spin
 *   {action: buyin, bet, buyinType}     a bought feature (its own library mode)
 *   {action: risk, bet}                 the risk wheel on the round's win (ours, not recorded)
 */
class MascotLiveClient
{
    private Client $http;

    private int $balance = 0;

    /** Seconds between requests (Cloudflare's rate limit). */
    public static float $gap = 0.6;

    private static float $lastCall = 0.0;

    /** @var array<string, mixed> */
    public array $init = [];

    /** Betboy's launch page (the client itself) */
    public string $page = '';

    public function __construct(public readonly string $server, public readonly string $origin)
    {
        $this->http = new Client(['timeout' => 45, 'http_errors' => false, 'cookies' => new CookieJar, 'headers' => [
            'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36',
            'Origin' => rtrim($origin, '/'), 'Referer' => rtrim($origin, '/').'/', 'Content-Type' => 'application/json',
        ]]);
    }

    /** From the launch: Betboy's URL redirects to the client's own page, on the session host. */
    public static function launch(string $url): self
    {
        $jar = new CookieJar;
        $http = new Client(['timeout' => 45, 'http_errors' => false, 'cookies' => $jar, 'headers' => ['User-Agent' => 'Mozilla/5.0']]);
        $r = $http->get($url, ['allow_redirects' => ['track_redirects' => true]]);
        $html = (string) $r->getBody();
        // pages differ in spacing and quotes: window.serverUrl="…" / window.serverUrl = '…'
        if (! preg_match('#window\.serverUrl\s*=\s*["\'](https://[^"\']+/spin\.php)["\']#', $html, $m) || ! preg_match('#window\.isDemo\s*=\s*true#', $html)) {
            throw new RuntimeException("Not a Mascot demo page: {$url}");
        }
        $client = new self($m[1], 'https://'.parse_url($m[1], PHP_URL_HOST));
        $client->page = $html;
        $client->http = new Client(['timeout' => 45, 'http_errors' => false, 'cookies' => $jar, 'headers' => [
            'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36',
            'Origin' => $client->origin, 'Referer' => $client->origin.'/', 'Content-Type' => 'application/json',
        ]]);

        return $client;
    }

    /** @return array<string, mixed> the init reply */
    public function open(): array
    {
        [$this->init] = $this->call(['action' => 'init']);
        if (! isset($this->init['bets'], $this->init['balance'], $this->init['betCoins'])) {
            throw new RuntimeException('Mascot init: '.mb_strimwidth((string) json_encode($this->init), 0, 300));
        }
        if (($this->init['nextAction'] ?? 'spin') !== 'spin') {
            throw new RuntimeException('Mascot init: a round left open ('.$this->init['nextAction'].')');
        }
        $this->balance = (int) $this->init['balance'];

        return $this->init;
    }

    public function balance(): int
    {
        return $this->balance;
    }

    public function bet(): int
    {
        return (int) min(array_map('intval', (array) $this->init['bets']));
    }

    /** Cents a round costs at the smallest bet: a spin, or the bought feature `$mode`. */
    public function stake(string $mode = ''): int
    {
        if ($mode === '') {
            return $this->bet() * (int) $this->init['betCoins'];
        }

        // a bought feature's price is in spins: offer.bet × the spin's stake
        return $this->bet() * (int) $this->init['betCoins'] * (int) (self::offer($this->init, $mode)['bet'] ?? PHP_INT_MAX);
    }

    /**
     * A bought feature of the setup: `regular:<id>` (buyin.regular[]) or `offer`.
     *
     * @param  array<string, mixed>  $init
     * @return array<string, mixed>|null
     */
    public static function offer(array $init, string $mode): ?array
    {
        $buyin = (array) ($init['buyin'] ?? []);
        if ($mode === 'offer') {
            return is_array($buyin['offer'] ?? null) ? $buyin['offer'] : null;
        }
        if (preg_match('/^regular:(\d+)$/', $mode, $m)) {
            foreach ((array) ($buyin['regular'] ?? []) as $o) {
                if ((int) ($o['id'] ?? -1) === (int) $m[1]) {
                    return $o;
                }
            }
        }

        return null;
    }

    /**
     * One whole round: the spin (or the bought feature), then each nextAction
     * the round asks for until it is over.
     *
     * @return array{bet: int, win: int, feature: bool, steps: list<array{cmd: string, req: string, reply: string}>}
     */
    public function round(string $mode = ''): array
    {
        $before = $this->balance;
        $bet = $this->bet();
        $req = $mode === '' ? ['action' => 'spin', 'bet' => $bet] : ['action' => 'buyin', 'bet' => $bet, 'buyinType' => (int) (self::offer($this->init, $mode)['id'] ?? 0)];
        [$reply, $raw, $sent] = $this->call($req);
        if (! isset($reply['balance'])) {
            throw new RuntimeException("Mascot {$req['action']}: ".mb_strimwidth($raw, 0, 400));
        }
        $steps = [['cmd' => $req['action'], 'req' => $sent, 'reply' => $raw]];
        for ($n = 0; ($reply['nextAction'] ?? 'spin') !== 'spin' && $n < 1000; $n++) {
            $next = (string) $reply['nextAction'];
            if (! preg_match('/^[a-z_]+$/', $next) || in_array($next, ['risk', 'buyin', 'init'], true)) {
                throw new RuntimeException("unknown reply: nextAction {$next}: ".mb_strimwidth($raw, 0, 800));
            }
            $args = ['action' => $next, 'bet' => $bet];
            if ($next === 'pick') {
                $args['pick'] = 0;
            }
            if (in_array($next, ['bonus', 'superbonus'], true)) {   // older games' pick-'em: an item not picked yet
                $picked = array_keys((array) ($reply[$next]['items'] ?? $reply['bonus']['items'] ?? []));
                for ($item = 1; in_array($item, $picked); $item++);
                $args['bonusItem'] = $item;
            }
            if ($next === 'feature' && is_array($reply['bonus']['field'] ?? null)) {   // card pick-'em (Queen of Spades): an unopened card (0)
                $args['pick'] = (int) array_search(0, array_values($reply['bonus']['field']), true);
            }
            try {
                [$reply, $raw, $sent] = $this->call($args);
            } catch (RuntimeException $e) {
                if (! isset($args['bonusItem']) || str_contains($e->getMessage(), 'rate limited')) {
                    throw $e;
                }
                $args['bonusItem'] = 0;
                [$reply, $raw, $sent] = $this->call($args);
            }
            if (! isset($reply['balance'])) {
                throw new RuntimeException("Mascot {$next}: ".mb_strimwidth($raw, 0, 400));
            }
            $steps[] = ['cmd' => $next, 'req' => $sent, 'reply' => $raw];
        }
        $this->balance = (int) $reply['balance'];

        return ['bet' => $this->stake($mode), 'win' => $this->balance - $before + $this->stake($mode), 'feature' => $mode !== '' || count($steps) > 1, 'steps' => $steps];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{0: array<string, mixed>, 1: string, 2: string} reply, raw reply, raw request
     */
    public function call(array $body): array
    {
        // Mascot's host sits behind Cloudflare, which answers too quick a client with "error code: 1015"
        $wait = self::$gap - (microtime(true) - self::$lastCall);
        if ($wait > 0) {
            usleep((int) ($wait * 1e6));
        }
        self::$lastCall = microtime(true);
        $req = (string) json_encode($body);
        for ($try = 0; ; $try++) {
            $raw = (string) $this->http->post($this->server, ['body' => $req])->getBody();
            if (! str_starts_with(trim($raw), 'error code:')) {
                break;
            }
            // blocked: Cloudflare lifts it after some minutes — wait it out (the request wasn't served)
            if ($try >= 8) {
                throw new RuntimeException("Mascot {$body['action']}: rate limited ({$raw})");
            }
            sleep(120);
            self::$lastCall = microtime(true);
        }
        $reply = (array) (json_decode($raw, true) ?? []);
        if (isset($reply['error'])) {
            throw new RuntimeException("Mascot {$body['action']}: ".mb_strimwidth($raw, 0, 400));
        }

        return [$reply, $raw, $req];
    }
}
