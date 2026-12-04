<?php

namespace App\Services\GamePlay\Quickspin;

use App\Services\GamePlay\NetEnt\BetboySite;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * A Betboy DEMO session of a Quickspin game (fun money only), played the way
 * its client plays it: JSON POSTs to `<SESSION><path>`, SESSION being
 * `https://<session>/skvCore/WebEngine.php?` (the path rides in the query string).
 *
 *   /capi/1.0/casino/token/gettoken    a token for the ticket
 *   /game/rmlogin/                     stats {b: cents}, config (reels, paytable), limits
 *                                      {legalBets: cents a round}, sid
 *   /game/play/ {ga: spin, ba: cents}  a round: generations (respins), winnings, win,
 *                                      ended — until it ends, more `play`s
 *                                      (ga spin: the next free spin; ga select: a pick)
 *   /game/gamefinished/                the round closed
 */
class QuickspinLiveClient
{
    private readonly Client $http;

    /** @var array<string, mixed> */
    public array $login = [];

    private string $sid = '';

    private int $balance = 0;

    private int $version = 1;

    /** Bet modes (Hidden Valley 2's wild modes): mode => its price, a bet unit's ba */
    /** Games (their `g`) whose choices are picks ({ga: pick, pick: n}), not selects. */
    public const array PICKS = ['hiddenvalley2'];

    public const array MODES = ['qso_hiddenvalley2' => [1 => 40, 2 => 60, 3 => 90]];

    /** The mode recorded in, if the game has them */
    public ?int $mode = null;

    /** @param array<string, string> $params the launch page's query parameters */
    public function __construct(public readonly string $server, public readonly string $ref, public readonly array $params, public readonly string $reels)
    {
        $this->http = new Client(['http_errors' => false, 'timeout' => 30, 'headers' => ['User-Agent' => 'Mozilla/5.0']]);
    }

    /** A fresh demo session of `$key` (qso_<ref>; Betboy only launches demos here). */
    public static function launch(BetboySite $betboy, string $key): self
    {
        $page = $betboy->demo($key)['page'];
        parse_str((string) parse_url($page, PHP_URL_QUERY), $q);
        $server = (string) ($q['SESSION'] ?? '');
        if (! str_starts_with($server, 'https://') || ! str_contains($page, '/qso/')) {
            throw new RuntimeException("Not a Quickspin launch page: {$page}");
        }
        // the page's own query string is split at the SESSION URL's "?": take it as Betboy wrote it
        $raw = (string) parse_url($page, PHP_URL_QUERY);
        $params = [];
        foreach (explode('&', $raw) as $pair) {
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            if ($k !== '' && $k !== 'SESSION') {
                $params[$k] = urldecode($v);
            }
        }
        $reels = isset($params['reels']) ? Http::withUserAgent('Mozilla/5.0')->timeout(30)->get($params['reels'])->body() : '';

        return new self($server, substr($key, 4), $params, $reels);
    }

    /** @return array<string, mixed> the rmlogin reply */
    public function open(): array
    {
        $t = $this->post('/capi/1.0/casino/token/gettoken', ['channel' => 'web', 'gameref' => $this->ref, 'partnerid' => $this->params['partnerid'] ?? '11',
            'ticket' => $this->params['ticket'] ?? '', 'clientid' => '']);
        $this->login = $this->post('/game/rmlogin/', ['token' => $t['response']['token'] ?? '', 'userid' => $t['response']['userid'] ?? '',
            'partnerid' => $this->params['partnerid'] ?? '11', 'channel' => 'web', 'clientid' => '', 'immediatePayouts' => 'false', 'g' => $this->ref]);
        if (! isset($this->login['sid'], $this->login['stats']['b'], $this->login['limits']['legalBets'])) {
            throw new RuntimeException('Quickspin rmlogin: '.mb_strimwidth((string) json_encode($this->login), 0, 300));
        }
        if (empty($this->login['refresh']['ended']) && ! empty($this->login['refresh'])) {
            throw new RuntimeException('Quickspin rmlogin: a round left open');
        }
        $this->sid = (string) $this->login['sid'];
        $this->balance = (int) $this->login['stats']['b'];

        return $this->login;
    }

    public function balance(): int
    {
        return $this->balance;
    }

    /** Cents a round is recorded at: the smallest legal bet. */
    public function stake(): int
    {
        if ($this->mode !== null) {   // a mode's price at the smallest bet unit
            return (int) (self::MODES['qso_'.$this->ref][$this->mode] ?? 0) * (int) min(self::legalBets($this->login));
        }

        return (int) min(self::legalBets($this->login));
    }

    /**
     * The legal bets (cents a round): a list, or (Joker Strike) a list per bet mode — the
     * ordinary bets are the first; the other modes are not offered here.
     *
     * @param  array<string, mixed>  $login
     * @return list<int>
     */
    public static function legalBets(array $login): array
    {
        $bets = (array) ($login['limits']['legalBets'] ?? []);

        return array_values(array_map('intval', is_array($bets[0] ?? null) ? $bets[0] : $bets));
    }

    /**
     * One whole round at the smallest bet — the spin, then its free spins / picks.
     *
     * @return array{win: int, steps: list<array{cmd: string, req: string, reply: string}>}
     */
    public function round(): array
    {
        $start = $this->balance;
        $steps = [];
        $ga = 'spin';
        for ($i = 0; $i < 500; $i++) {
            // the round's next play: a spin — or, when the server will have none (a pick is
            // due: Prime Zone's choice of free spins), a select of an option at random
            // (Hidden Valley 2's client picks a bonus symbol: `pick` — its server takes a `select` too,
            // but answers it without the `picked` spin the client resumes from)
            $choice = in_array($this->ref, self::PICKS, true) ? fn ($o) => ['ga' => 'pick', 'pick' => $o] : fn ($o) => ['ga' => 'select', 'option' => $o];
            $tries = $i === 0 ? [['ga' => 'spin']] : [['ga' => 'spin'], ...array_map($choice, self::shuffled(range(0, 5)))];
            $reply = [];
            foreach ($tries as $try) {
                $req = ['sid' => $this->sid, 'g' => $this->ref, 'ba' => (string) $this->stake(),
                    'restoreVersion' => (string) $this->version++, 'immediatePayouts' => 'false', 'restoreState' => 'spin=0'] + $try
                    + ($this->mode !== null ? ['wildMode' => $this->mode] : []);
                [$reply, $raw] = $this->exchange('/game/play/', $req);
                if (isset($reply['ended'])) {
                    break;
                }
            }
            if (! isset($reply['stats']['b'], $reply['ended'])) {
                throw new RuntimeException('Quickspin play: '.mb_strimwidth($raw, 0, 300));
            }
            $steps[] = ['cmd' => (string) $req['ga'], 'req' => (string) json_encode($req), 'reply' => $raw];
            if (! empty($reply['ended'])) {
                break;
            }
        }
        if (empty($reply['ended'])) {
            throw new RuntimeException('Quickspin: the round never ended');
        }
        $this->post('/game/gamefinished/', ['sid' => $this->sid, 'g' => $this->ref, 'restoreVersion' => (string) $this->version++]);
        $this->balance = (int) $reply['stats']['b'];
        $win = $this->balance - $start + $this->stake();

        return ['win' => $win, 'steps' => $steps];
    }

    /**
     * @param  list<int>  $a
     * @return list<int>
     */
    private static function shuffled(array $a): array
    {
        shuffle($a);

        return $a;
    }

    /**
     * What the client sends next in a round not ended: a pick when the reply asks
     * for one, else the next spin.
     *
     * @param  array<string, mixed>  $reply
     */
    public static function nextAction(array $reply): string
    {
        return ! empty($reply['pick']) || ! empty($reply['picks']) || ! empty($reply['select']) || ($reply['nextAction'] ?? '') === 'select' ? 'select' : 'spin';
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function post(string $path, array $body): array
    {
        return $this->exchange($path, $body)[0];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function exchange(string $path, array $body): array
    {
        $raw = (string) $this->http->post($this->server.$path, ['body' => json_encode($body), 'headers' => ['Content-Type' => 'application/json']])->getBody();

        return [(array) (json_decode($raw, true) ?? []), $raw];
    }
}
