<?php

namespace App\Console\Commands\PushGaming;

use App\Console\Commands\Kkm\SampleOnSharedSessions;
use App\Models\PushGamingRound;
use App\Services\GamePlay\Protocol\PushGamingProtocol;
use App\Services\GamePlay\PushGaming\PushGamingLibrary;
use App\Services\GamePlay\PushGaming\PushGamingLiveClient;

/**
 * Record whole rounds of a Push Gaming slot into its outcome library
 * (`pushgaming_rounds`), a bought feature's into its own mode.
 *
 *   php artisan pushgaming:sample bigbamboo_pg --rounds=3000
 *   php artisan pushgaming:sample bigbamboo_pg --rounds=60 --mode=high-free-spins
 *
 * `--calibrate=<bet>` records at that bet (cents) into mode `~cal[:<mode>]`
 * (never served): what tells the money fields of a reply from the rest.
 *
 * @extends SampleOnSharedSessions<PushGamingLiveClient>
 */
class PushGamingSampleCommand extends SampleOnSharedSessions
{
    protected const int MAX_ERRORS = 25;

    protected $description = 'Record demo rounds of a Push Gaming slot into its outcome library';

    public function __construct()
    {
        $this->signature = 'pushgaming:sample {game : Betboy game id or name (bigbamboo_pg, "Big Bamboo")}'.self::sharedOptions();
        parent::__construct();
    }

    protected function library(): PushGamingLibrary
    {
        return app(PushGamingLibrary::class);
    }

    protected static function connect(string $page): PushGamingLiveClient
    {
        $client = PushGamingLiveClient::fromPage($page);
        $client->open();
        $client->learnModes();

        return $client;
    }

    protected function store(string $key, string $mode, array $round): PushGamingRound
    {
        return self::keep($key, $this->recordedMode($mode), $round);
    }

    /** @param array{bet: int, win: int, feature: bool, steps: list<array{cmd: string, req: string, reply: string}>, level?: bool} $round */
    public static function keep(string $key, string $mode, array $round): PushGamingRound
    {
        return PushGamingRound::create([
            // Jammin' Jars 2: a spin that fills the Giga Jar is served when the player's own vinyls do
            'game_key' => $key, 'mode' => $mode === '' && ! empty($round['level']) ? PushGamingProtocol::JAR_MODE : $mode,
            'bet' => $round['bet'], 'win' => $round['win'], 'feature' => $round['feature'], 'steps' => $round['steps'], 'created_at' => now(),
        ]);
    }
}
