<?php

namespace App\Services\GamePlay\Relax;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\TransferException;
use RuntimeException;

/**
 * A bare client for Relax Gaming's game server as Betboy runs it (an emulator,
 * `skvCore/WebEngine.php`), used at import time to read a game's setup and
 * record whole rounds for its outcome library. Fun credits only: Betboy's
 * DEMO launches (10000 cents).
 *
 * Betboy's launch page is the Relax client's own page (`<base>` on
 * `https://static.joker-entry.link/rg/<game>/`; older builds: a redirect to
 * `rg/commonStatic/frame.html?session=<host>`). The launch host serves the
 * client's config: `rg/config.php` (window.config: the server's URL, the game
 * id, its paylines / paytable / reel sets), `rg/cdnconfig.php` →
 * `rg/getclientconfig.php` (UI switches, the server again) and
 * `rg/translation.php`. Wire — JSON POSTed to `{server}?/<action>`:
 *
 *   gettoken, rmlogin          the session (sid) and setup: config (bet sizes,
 *                              buyFeatureCost…), limits (legalBets), refresh (the last round)
 *   play {ga: spin, ba[, buyFeature, <mode field>]}   a whole round in one reply
 *                              (`ended`), unless it waits for the player's choice:
 *   play {ga: pick, pick}      a choice offered (Iron Bank: legalPicks; Beast Mode:
 *                              its free spins mode × gamble or not)
 *   play {ga: play|gamble}     Dead Riders Trail's wheel prize: take it or gamble it
 *   gamefinished, ping         acks
 *
 * Money is cents (stats.b the balance).
 */
class RelaxLiveClient
{
    /** The ticket every Betboy Relax page carries. */
    public const string TICKET = '744318416-8415ab939a5706ec8b4442e36101b5dd';

    /**
     * The choices a pick takes where the reply does not list them (`legalPicks`):
     * Beast Mode's `pick` is its free spins mode (1 Mystery Symbol, 3 Multiplier
     * Ladder, 5 Expanding Wild) or, gambled, one below it; Temple Tumble's its
     * free spins type (1 multipliers, 2 mix, 3 spins).
     */
    public const array PICKS = ['beastmode' => [0, 1, 2, 3, 4, 5], 'templetumble' => [1, 2, 3]];

    /** Milliseconds between rounds. */
    private const int PACE_MS = 200;

    private Client $http;

    private int $balance = 0;

    private int $version = 1;

    /** @var array<string, mixed> the rmlogin reply */
    public array $login = [];

    /** Betboy's launch page */
    public string $page = '';

    /** rg/config.php, as served */
    public string $configJs = '';

    /** rg/getclientconfig.php, as served */
    public string $clientConfig = '';

    /** rg/translation.php, as served */
    public string $translation = '';

    public string $gameId = '';

    public string $sid = '';

    /** The request field naming a bought feature's mode, when it has several (Money Train 3: buyFeatureMode; Dead Riders Trail: mode). */
    public string $modeField = 'buyFeatureMode';

    /** At a choice, the action to take (`pick:5`, `gamble`); null: one at random */
    public ?string $choose = null;

    /** The bet level rounds are played at, cents (null: the smallest) */
    public ?int $betLevel = null;

    public function __construct(public readonly string $server, public readonly string $host)
    {
        $this->http = new Client(['timeout' => 60, 'http_errors' => false, 'cookies' => new CookieJar, 'headers' => [
            'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36',
        ]]);
    }

    /** From the launch URL (Betboy's session host): its page, config.php, the client config and translations. */
    public static function launch(string $url): self
    {
        $http = new Client(['timeout' => 45, 'http_errors' => false, 'headers' => ['User-Agent' => 'Mozilla/5.0']]);
        $get = fn (string $u) => self::unfiltered(fn () => (string) $http->get($u)->getBody());
        $host = rtrim((string) preg_replace('#^(https://[^/]+).*$#', '$1', $url), '/');
        $html = $get($url);
        $config = $get("{$host}/rg/config.php");
        if (! preg_match("#\bSERVER_URL:\s*'([^']+)'#", $config, $s) || ! preg_match("#\bGAME_ID:\s*'([\w-]+)'#", $config, $g)) {
            throw new RuntimeException("Not a Relax launch: {$host}/rg/config.php has no SERVER_URL / GAME_ID: ".mb_strimwidth($config, 0, 300));
        }
        $client = new self(rtrim($s[1], '?').'?', $host);   // as the client: "…/WebEngine.php?" + "/<action>"
        $client->page = $html;
        $client->configJs = $config;
        $client->gameId = $g[1];
        $cdn = json_decode($get("{$host}/rg/cdnconfig.php"), true);
        $client->clientConfig = $get((string) ($cdn['clientconfigurl'] ?? "{$host}/rg/getclientconfig.php")
            .'?'.http_build_query(['gameref' => $g[1], 'partnerid' => '123', 'versionstring' => '2.0.0']));
        if (! is_array(json_decode($client->clientConfig, true))) {
            throw new RuntimeException('Relax getclientconfig: '.mb_strimwidth($client->clientConfig, 0, 300));
        }
        $client->translation = $get("{$host}/rg/translation.php?".http_build_query(['style' => 'dotted', 'context' => $g[1], 'locale' => 'en_GB']));

        return $client;
    }

    /**
     * Betboy's host answers "filter error" (a plain-text page) when it is asked too
     * often: wait it out — up to ~10 minutes — rather than give up the session.
     *
     * @param  callable(): string  $fetch
     */
    private static function unfiltered(callable $fetch): string
    {
        for ($try = 0; ; $try++) {
            $body = $fetch();
            if (trim($body) !== 'filter error' || $try >= 20) {
                return $body;
            }
            sleep(30);
        }
    }

    /** @return array<string, mixed> the rmlogin reply */
    public function open(): array
    {
        $t = $this->call('gettoken', ['gameref' => $this->gameId, 'ticket' => self::TICKET, 'partnerid' => '123', 'mode' => 'dev',
            'channel' => 'web', 'clientid' => '', 'clientversion' => '2.0.0'])[0];
        $this->login = $this->call('rmlogin', ['token' => $t['response']['token'] ?? 'token', 'userid' => $t['response']['userid'] ?? 'userid',
            'mode' => 'dev', 'partnerid' => '123', 'channel' => 'web', 'clientid' => '', 'g' => $this->gameId,
            'immediatePayouts' => false, 'acceptFreespinsMidsession' => true, 'clientversion' => '2.0.0'])[0];
        if (! isset($this->login['sid'], $this->login['stats']['b'], $this->login['limits']['legalBets'])) {
            throw new RuntimeException('Relax rmlogin: '.mb_strimwidth((string) json_encode($this->login), 0, 300));
        }
        if (($this->login['refresh']['ended'] ?? true) === false) {
            throw new RuntimeException('Relax rmlogin: a round left open');
        }
        $this->sid = (string) $this->login['sid'];
        $this->balance = (int) $this->login['stats']['b'];
        $this->version = 1;

        return $this->login;
    }

    public function balance(): int
    {
        return $this->balance;
    }

    /** The smallest bet level, cents. */
    public function bet(): int
    {
        return (int) min(array_map('intval', (array) $this->login['limits']['legalBets']));
    }

    /** The bet rounds are played at. */
    public function playBet(): int
    {
        return $this->betLevel ?? $this->bet();
    }

    /**
     * Bought features, mode => price in bets: '' the one feature (buyFeatureCost a
     * number), else each mode — named ({lite1: 20}, Money Train 3) or by index
     * ([50, 90, 250], Dead Riders Trail: mode0, mode1, mode2 — sent as 0, 1, 2).
     *
     * @param  array<string, mixed>  $login
     * @return array<string, int>
     */
    public static function buyModes(array $login): array
    {
        $cost = $login['config']['buyFeatureCost'] ?? null;
        if (is_int($cost) || is_float($cost) || (is_string($cost) && is_numeric($cost))) {
            return (int) $cost > 0 ? ['buy' => (int) $cost] : [];
        }
        $out = [];
        foreach ((array) $cost as $i => $c) {
            if (is_array($c)) {
                foreach ($c as $name => $x) {
                    $out[(string) $name] = (int) $x;
                }
            } elseif (is_numeric($c)) {
                $out['mode'.$i] = (int) $c;   // (not "0": a falsy option)
            }
        }

        return $out;
    }

    /** A bought feature's mode as the request names it: mode2 → 2, lite1 → lite1. */
    public static function modeValue(string $mode): int|string
    {
        return preg_match('/^mode(\d+)$/', $mode, $m) ? (int) $m[1] : $mode;
    }

    /** The library mode of a bought feature's request value: 2 → mode2. */
    public static function modeName(mixed $value): string
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? 'mode'.$value : (string) $value;
    }

    /** Cents a round costs: a spin, or the bought feature `$mode` (× its price). */
    public function stake(string $mode = ''): int
    {
        return $this->playBet() * ($mode === '' ? 1 : (self::buyModes($this->login)[$mode] ?? PHP_INT_MAX));
    }

    /**
     * One whole round: the spin (or the bought feature), then each choice it waits
     * for, until it has ended.
     *
     * @return array{bet: int, win: int, feature: bool, steps: list<array{cmd: string, req: string, reply: string}>}
     */
    public function round(string $mode = ''): array
    {
        usleep(self::PACE_MS * 1000);   // (asked too often, Betboy's host filters: see unfiltered())
        $before = $this->balance;
        $ba = $this->stake($mode);
        $req = ['g' => $this->gameId, 'sid' => $this->sid, 'restoreState' => ['spinInProgress' => true], 'restoreVersion' => $this->version++,
            'ba' => $ba, 'ga' => 'spin', 'timestamp' => (int) (microtime(true) * 1000)];
        if ($mode !== '') {
            $req['buyFeature'] = true;
            if ($mode !== 'buy') {
                $req[$this->modeField] = self::modeValue($mode);
            }
        }
        [$reply, $raw, $sent] = $this->call('play', $req);
        $steps = [['cmd' => 'spin', 'req' => $sent, 'reply' => $raw]];
        for ($n = 0; ($reply['ended'] ?? null) !== true; $n++) {
            if ($n >= 10 || ($reply['ended'] ?? null) !== false) {
                throw new RuntimeException('unknown reply: '.mb_strimwidth($raw, 0, 800));
            }
            $cmd = $this->decide($reply, $raw);
            [$ga, $pick] = array_pad(explode(':', $cmd, 2), 2, null);
            $req = ['g' => $this->gameId, 'sid' => $this->sid, 'restoreVersion' => $this->version++, 'ba' => $this->playBet(), 'ga' => $ga]
                + ($pick !== null ? ['pick' => (int) $pick] : []) + ($ga !== 'pick' ? ['dropOutSymbols' => false] : []) + ['timestamp' => (int) (microtime(true) * 1000)];
            [$reply, $raw, $sent] = $this->call('play', $req);
            $steps[] = ['cmd' => $cmd, 'req' => $sent, 'reply' => $raw];
        }
        $this->balance = (int) $reply['stats']['b'];
        try {   // an ack: the round is over either way
            $this->call('gamefinished', ['g' => $this->gameId, 'sid' => $this->sid, 'restoreVersion' => $this->version++]);
        } catch (RuntimeException) {
        }
        $feature = $mode !== '';
        foreach ($steps as $s) {
            // (Banana Town plays its free spins in the reply without subgameTriggered)
            $x = (array) json_decode($s['reply'], true);
            $feature = $feature || (bool) ($x['subgameTriggered'] ?? false) || ! empty($x['freespins']) || ! empty($x['respins']) || ! empty($x['bonusRounds']);
        }

        return ['bet' => $ba, 'win' => $this->balance - $before + $ba, 'feature' => $feature, 'steps' => $steps];
    }

    /**
     * The choices a reply waiting for the player offers, as step commands
     * (`pick:<n>`, `play`, `gamble`).
     *
     * @param  array<string, mixed>  $reply
     * @return list<string>
     */
    public static function choices(string $gameId, array $reply): array
    {
        if (is_array($reply['legalPicks'] ?? null) && $reply['legalPicks'] !== []) {
            return array_map(fn ($p) => 'pick:'.(int) $p, $reply['legalPicks']);
        }
        if (is_array($reply['pickChoices'] ?? null) && $reply['pickChoices'] !== []) {
            return array_values(array_map('strval', $reply['pickChoices']));
        }
        if (isset(self::PICKS[$gameId])) {
            return array_map(fn (int $p) => "pick:{$p}", self::PICKS[$gameId]);
        }

        return [];
    }

    /** @param array<string, mixed> $reply */
    private function decide(array $reply, string $raw): string
    {
        $options = self::choices($this->gameId, $reply);
        if ($options === []) {
            throw new RuntimeException('unknown reply: a round waiting for a choice it does not name: '.mb_strimwidth($raw, 0, 800));
        }
        if ($this->choose !== null && in_array($this->choose, $options, true)) {
            return $this->choose;
        }

        return $options[array_rand($options)];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{0: array<string, mixed>, 1: string, 2: string} reply, raw reply, raw request
     */
    public function call(string $action, array $body): array
    {
        $req = (string) json_encode($body, JSON_UNESCAPED_SLASHES);
        $post = function () use ($action, $req): string {
            $r = $this->http->post($this->server.'/'.$action, ['body' => $req, 'headers' => ['Content-Type' => 'application/json']]);
            $raw = (string) $r->getBody();

            return $r->getStatusCode() >= 500 && trim($raw) !== 'filter error' ? "HTTP {$r->getStatusCode()}: {$raw}" : $raw;
        };
        for ($try = 0; ; $try++) {
            try {
                // a filtered request never reached the game (Betboy's host turned it away), a
                // play too: asked again (keep() drops a round whose balance moved otherwise)
                $raw = self::unfiltered($post);
                if (! str_starts_with($raw, 'HTTP ') || $try >= 2 || $action === 'play') {
                    break;
                }
            } catch (TransferException $e) {
                if ($try >= 2 || $action === 'play') {   // a bet may have been taken: the session is dropped
                    throw new RuntimeException("Relax {$action}: ".$e->getMessage());
                }
            }
            sleep(2);
        }
        $reply = json_decode($raw, true);
        if (! is_array($reply) || isset($reply['errorCode']) || isset($reply['error']) || ($reply['status'] ?? 'ok') !== 'ok' && $action !== 'play') {
            throw new RuntimeException("Relax {$action}: ".mb_strimwidth($raw, 0, 400));
        }

        return [$reply, $raw, $req];
    }
}
