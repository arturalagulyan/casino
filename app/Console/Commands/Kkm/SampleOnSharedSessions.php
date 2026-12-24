<?php

namespace App\Console\Commands\Kkm;

use App\Services\GamePlay\Kkm\DemoSessions;
use App\Services\GamePlay\NetEnt\BetboySite;
use GuzzleHttp\Client;
use Throwable;

/**
 * A recorder that uses every demo session up: what one recorded mode leaves of
 * its fun credits the next one plays on, within an import (a pool) and from one
 * run to the next ({@see DemoSessions}). Betboy limits launches, and a session
 * lives half an hour.
 *
 * A subclass's live client has, besides what {@see SampleBetboyRecordedGame}
 * asks for: page (the launch page), launchedAt, gameId, modes (feature => price
 * in bets), betLevel and choose.
 *
 * @template C of object
 */
abstract class SampleOnSharedSessions extends SampleBetboyRecordedGame
{
    /** Sessions of this process with fun credits left, by game. @var array<string, array<int, C>> */
    private static array $sessions = [];

    /** The session being recorded on. @var C|null */
    private ?object $playing = null;

    /** @return C a client on a launch page, opened */
    abstract protected static function connect(string $page): object;

    /** The launch page at a launch's URL. */
    protected static function page(string $url): string
    {
        return (string) (new Client(['timeout' => 45, 'headers' => ['User-Agent' => 'Mozilla/5.0']]))->get($url)->getBody();
    }

    protected static function sharedOptions(): string
    {
        return self::commonOptions().'
        {--choose= : At a choice, take this option; default: one at random}
        {--calibrate= : Record at this bet (cents) into mode ~cal[:<mode>]}';
    }

    /** A session that can afford the mode: one still open, or a new one. */
    protected function launch(BetboySite $betboy, string $key): object
    {
        $mode = (string) $this->option('mode');
        foreach (self::$sessions[$key] ?? [] as $i => $client) {
            unset(self::$sessions[$key][$i]);   // back in once it is done with
            if (DemoSessions::expired($client->launchedAt)) {
                continue;
            }
            $this->set($client);
            if (($mode === '' || isset($client->modes[$mode])) && $client->balance() >= $client->stake($mode)) {
                return $this->playing = $client;
            }
            self::$sessions[$key][$i] = $client;
        }
        $client = static::open($betboy, $key, fn (object $c) => $this->set($c) && ($mode === '' || isset($c->modes[$mode])) && $c->balance() >= $c->stake($mode));

        return $this->playing = $client;
    }

    private function set(object $client): bool
    {
        $client->betLevel = $this->option('calibrate') ? (int) $this->option('calibrate') : null;
        $client->choose = $this->option('choose') === null ? null : (int) $this->option('choose');

        return true;
    }

    protected function affordable(object $client, string $mode): bool
    {
        if (DemoSessions::expired($client->launchedAt)) {
            $this->playing = null;

            return false;
        }
        if (parent::affordable($client, $mode)) {
            return true;
        }
        self::pool((string) $client->gameId, $client);
        $this->playing = null;

        return false;
    }

    public function handle(BetboySite $betboy): int
    {
        $this->playing = null;
        try {
            return parent::handle($betboy);
        } finally {
            if ($this->playing !== null) {
                self::pool($this->playing->gameId, $this->playing);
            }
        }
    }

    /** @param C $client */
    public static function pool(string $key, object $client): void
    {
        self::$sessions[$key][spl_object_id($client)] = $client;
    }

    /**
     * A demo session that will do, left over from an earlier run, or a new launch.
     *
     * @param  (callable(C): bool)|null  $fits  default: it can afford a plain round
     * @return C
     */
    public static function open(BetboySite $betboy, string $key, ?callable $fits = null): object
    {
        $fits ??= fn (object $c) => $c->balance() >= $c->bet();
        $poor = [];
        try {
            while (($kept = DemoSessions::take($key)) !== null) {
                try {
                    $client = static::connect($kept['launch']);
                    $client->launchedAt = $kept['at'];
                } catch (Throwable) {
                    continue;   // it has ended
                }
                if ($fits($client)) {
                    return $client;
                }
                $poor[] = $kept;
            }
        } finally {
            foreach ($poor as $kept) {
                DemoSessions::put($key, $kept['launch'], $kept['at']);
            }
        }
        $url = $betboy->launchUrl($key);
        $at = time();
        $client = static::connect(static::page($url));
        $client->launchedAt = $at;
        $fits($client);

        return $client;
    }

    /** The import is over: its sessions' credits are left for the next. */
    public static function leave(string $key): void
    {
        foreach (self::$sessions[$key] ?? [] as $client) {
            if (! DemoSessions::expired($client->launchedAt)) {
                DemoSessions::put($key, $client->page, $client->launchedAt);
            }
        }
        self::$sessions[$key] = [];
    }

    /** The library mode a round goes to. */
    protected function recordedMode(string $mode): string
    {
        return $this->option('calibrate') ? '~cal'.($mode !== '' ? ":{$mode}" : '') : $mode;
    }
}
