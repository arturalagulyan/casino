<?php

namespace App\Services\GamePlay\Hacksaw;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\TransferException;
use RuntimeException;

/**
 * A bare client for Hacksaw Gaming's RGS as Betboy runs it, used at import
 * time to read a game's setup and record whole rounds for its outcome
 * library. Fun credits only: Betboy's DEMO launches (10000 cents).
 *
 * Betboy's launch page is the Hacksaw client itself: `<base>` on its static
 * host (`https://static.joker-entry.link/hs/<game>/`) and the RGS (`env`) in
 * `window.location.search2`. Wire — JSON POSTed to `{env}/play/…`:
 *
 *   authenticate {gameId, …}             setup: betLevels (cents), bonusGames (bought
 *                                        features: bonusGameId, betCostMultiplier)
 *   bet {bets: [{betAmount[, buyBonus]}]}   a whole round in one reply: round.events
 *                                        (reveal, feature_enter, fs_reveal, …); status
 *                                        `wfwpc` while the win waits to be shown,
 *                                        `completed` when there is none
 *   bet {roundId, continueInstructions: {action}}   the round's next step: the win
 *                                        presentation done (`win_presentation_complete`)
 *                                        or a choice the round offers (possibleActions)
 *
 * GET `{env}/meta/gameInfo?gameId=…` is the game's rules screen data.
 */
class HacksawLiveClient
{
    private Client $http;

    private int $balance = 0;

    private int $seq = 1;

    /** @var array<string, mixed> */
    public array $auth = [];

    /** @var array<string, mixed>|null */
    public ?array $gameInfo = null;

    /** Betboy's launch page (the client itself) */
    public string $page = '';

    public int $gameId = 0;

    /** At a choice the round offers, the action to take when it is offered (Le Pharaoh: lives); else the first */
    public ?string $choose = null;

    /** "/" when the client calls its paths with a trailing slash (older builds: play/bet/, meta/gameInfo/?…) */
    private string $slash = '';

    public function __construct(public readonly string $env)
    {
        $this->http = new Client(['timeout' => 60, 'http_errors' => false, 'cookies' => new CookieJar, 'headers' => [
            'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36',
        ]]);
    }

    /** From the launch: Betboy's URL serves the client's own page, its RGS in search2's `env`. */
    public static function launch(string $url): self
    {
        $html = (string) (new Client(['timeout' => 45, 'http_errors' => false, 'headers' => ['User-Agent' => 'Mozilla/5.0']]))->get($url)->getBody();
        if (! preg_match('#window\.location\.search2\s*=\s*"([^"]+)"#', $html, $s)) {
            throw new RuntimeException("Not a Hacksaw launch page: {$url}");
        }
        parse_str(ltrim(html_entity_decode($s[1]), '?'), $q);
        if (! preg_match('#^https://[^/]+/\S+$#', (string) ($q['env'] ?? '')) || ! ctype_digit((string) ($q['gameid'] ?? ''))) {
            throw new RuntimeException("Hacksaw launch page without env / gameid: {$s[1]}");
        }
        $client = new self((string) $q['env']);   // as the client: env + "/play/…" ("…/WebEngine.php?", "…/hs/")
        $client->page = $html;
        $client->gameId = (int) $q['gameid'];

        return $client;
    }

    /** @return array<string, mixed> the authenticate reply */
    public function open(): array
    {
        $body = ['seq' => 1, 'partner' => 'demo', 'gameId' => $this->gameId, 'gameVersion' => '',
            'currency' => 'NAN', 'languageCode' => 'en', 'mode' => 2, 'branding' => 'default', 'channel' => 1,
            'userAgent' => 'Mozilla/5.0', 'token' => '123131'];
        try {
            $this->auth = $this->call('play/authenticate', $body)[0];
        } catch (RuntimeException $e) {
            if (! str_contains($e->getMessage(), '404 Page Not Found') || $this->slash !== '') {
                throw $e;
            }
            $this->slash = '/';
            $this->auth = $this->call('play/authenticate', $body)[0];
        }
        if (! isset($this->auth['betLevels'], $this->auth['sessionUuid'], $this->auth['accountBalance']['balance'])) {
            throw new RuntimeException('Hacksaw authenticate: '.mb_strimwidth((string) json_encode($this->auth), 0, 300));
        }
        if (($this->auth['roundStatus'] ?? null) !== null) {
            throw new RuntimeException('Hacksaw authenticate: a round left open ('.$this->auth['roundStatus'].')');
        }
        $this->balance = (int) $this->auth['accountBalance']['balance'];
        $this->seq = 1;

        return $this->auth;
    }

    /** @return array<string, mixed> the rules screen's data (meta/gameInfo) */
    public function gameInfo(): array
    {
        $raw = (string) $this->http->get($this->env.'/meta/gameInfo'.$this->slash.'?'.http_build_query(['gameId' => $this->gameId, 'currency' => 'NAN',
            'rm' => $this->auth['rm'] ?? '96', 'jurisdiction' => $this->auth['jurisdiction'] ?? 'curacao', 'partner' => 'demo']))->getBody();
        $info = json_decode($raw, true);
        if (! is_array($info) || (string) ($info['statusCode'] ?? '') !== '0') {
            throw new RuntimeException('Hacksaw gameInfo: '.mb_strimwidth($raw, 0, 300));
        }

        return $this->gameInfo = $info;
    }

    public function balance(): int
    {
        return $this->balance;
    }

    /** The smallest bet level, cents. */
    public function bet(): int
    {
        return (int) min(array_map('intval', (array) $this->auth['betLevels']));
    }

    /** Cents a round costs at the smallest bet: a spin, or the bought bonus game `$mode` (× its betCostMultiplier). */
    public function stake(string $mode = ''): int
    {
        return $this->bet() * ($mode === '' ? 1 : (int) (self::bonusGame($this->auth, $mode)['betCostMultiplier'] ?? PHP_INT_MAX));
    }

    /**
     * @param  array<string, mixed>  $auth
     * @return array<string, mixed>|null
     */
    public static function bonusGame(array $auth, string $id): ?array
    {
        foreach ((array) ($auth['bonusGames'] ?? []) as $g) {
            if (is_array($g) && (string) ($g['bonusGameId'] ?? '') === $id) {
                return $g;
            }
        }

        return null;
    }

    /**
     * One whole round: the bet (or the bought bonus game), then each step the
     * round waits for — a choice it offers, then its win presentation — until
     * it is completed.
     *
     * @return array{bet: int, win: int, feature: bool, steps: list<array{cmd: string, req: string, reply: string}>}
     */
    public function round(string $mode = ''): array
    {
        $before = $this->balance;
        $bet = ['betAmount' => (string) $this->bet()] + ($mode !== '' ? ['buyBonus' => $mode] : []);
        [$reply, $raw, $sent] = $this->call('play/bet', ['seq' => ++$this->seq, 'sessionUuid' => $this->auth['sessionUuid'],
            'bets' => [$bet], 'offerId' => null, 'promotionId' => null, 'autoplay' => false]);
        $steps = [['cmd' => 'bet', 'req' => $sent, 'reply' => $raw]];
        $feature = $mode !== '';
        for ($n = 0; ($reply['round']['status'] ?? '') !== 'completed'; $n++) {
            $round = (array) ($reply['round'] ?? []);
            $actions = array_values(array_filter((array) ($round['possibleActions'] ?? []), 'is_string'));
            if ($n >= 60 || ! isset($round['status'], $round['roundId'])) {
                throw new RuntimeException('unknown reply: round '.mb_strimwidth($raw, 0, 800));
            }
            if ($round['status'] === 'wfwpc' && $actions === []) {
                $action = 'win_presentation_complete';
            } elseif ($actions !== []) {
                // a choice the round offers (gamble or collect, a bonus to pick): the first
                // that isn't a gamble — the gamble is never recorded
                $pick = array_values(array_filter($actions, fn (string $a) => ! in_array($a, ['gamble', 'double'], true)));
                $action = in_array($this->choose, $pick, true) ? $this->choose : ($pick[0] ?? throw new RuntimeException('unknown reply: actions '.implode(',', $actions).': '.mb_strimwidth($raw, 0, 800)));
            } else {
                throw new RuntimeException("unknown reply: status {$round['status']}: ".mb_strimwidth($raw, 0, 800));
            }
            [$reply, $raw, $sent] = $this->call('play/bet', ['seq' => ++$this->seq, 'sessionUuid' => $this->auth['sessionUuid'],
                'roundId' => (string) $round['roundId'], 'continueInstructions' => ['action' => $action]]);
            $steps[] = ['cmd' => $action, 'req' => $sent, 'reply' => $raw];
        }
        foreach ($steps as $s) {
            foreach ((array) (json_decode($s['reply'], true)['round']['events'] ?? []) as $e) {
                $feature = $feature || in_array($e['etn'] ?? null, ['feature_enter', 'bonus_spin'], true);   // a bonus feature entered (not a cascade, a respin…; Chaos Crew: bonus_spin)
            }
        }
        $this->balance = (int) $reply['accountBalance']['balance'];

        return ['bet' => $this->stake($mode), 'win' => $this->balance - $before + $this->stake($mode), 'feature' => $feature, 'steps' => $steps];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{0: array<string, mixed>, 1: string, 2: string} reply, raw reply, raw request
     */
    public function call(string $path, array $body): array
    {
        $req = (string) json_encode($body, JSON_UNESCAPED_SLASHES);
        for ($try = 0; ; $try++) {
            try {
                $r = $this->http->post($this->env.'/'.$path.$this->slash, ['body' => $req, 'headers' => ['Content-Type' => 'application/json']]);
                $raw = (string) $r->getBody();
                if ($r->getStatusCode() < 500 || $try >= 2 || $path === 'play/bet') {
                    break;
                }
            } catch (TransferException $e) {
                if ($try >= 2 || $path === 'play/bet') {   // a bet may have been taken: the session is dropped
                    throw new RuntimeException("Hacksaw {$path}: ".$e->getMessage());
                }
            }
            sleep(2);
        }
        $reply = json_decode($raw, true);
        if (! is_array($reply) || (int) ($reply['statusCode'] ?? 0) !== 0) {
            throw new RuntimeException("Hacksaw {$path}: ".mb_strimwidth($raw, 0, 400));
        }

        return [$reply, $raw, $req];
    }
}
