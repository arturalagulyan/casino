<?php

namespace App\Console\Commands\Nolimit;

use App\Console\Commands\Kkm\SampleOnSharedSessions;
use App\Models\NolimitRound;
use App\Services\GamePlay\Nolimit\NolimitLibrary;
use App\Services\GamePlay\Nolimit\NolimitLiveClient;

/**
 * Record whole rounds of a Nolimit City slot into its outcome library
 * (`nolimit_rounds`), a bought feature's (or boosted bet's) into its own mode.
 *
 *   php artisan nolimit:sample deadwood_nl --rounds=3000
 *   php artisan nolimit:sample deadwood_nl --rounds=100 --mode=FREESPIN
 *
 * @extends SampleOnSharedSessions<NolimitLiveClient>
 */
class NolimitSampleCommand extends SampleOnSharedSessions
{
    protected const int MAX_ERRORS = 25;

    protected $description = 'Record demo rounds of a Nolimit City slot into its outcome library';

    public function __construct()
    {
        $this->signature = 'nolimit:sample {game : Betboy game id or name (deadwood_nl, "Deadwood")}'.self::sharedOptions();
        parent::__construct();
    }

    protected function library(): NolimitLibrary
    {
        return app(NolimitLibrary::class);
    }

    protected static function connect(string $page): NolimitLiveClient
    {
        $client = NolimitLiveClient::fromPage($page);
        $client->open();

        return $client;
    }

    protected function store(string $key, string $mode, array $round): NolimitRound
    {
        return NolimitRound::create(['game_key' => $key, 'mode' => $this->recordedMode($mode), 'created_at' => now()] + $round);
    }
}
