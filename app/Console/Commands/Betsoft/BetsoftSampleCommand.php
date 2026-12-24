<?php

namespace App\Console\Commands\Betsoft;

use App\Console\Commands\Kkm\SampleOnSharedSessions;
use App\Models\BetsoftRound;
use App\Services\GamePlay\Betsoft\BetsoftLibrary;
use App\Services\GamePlay\Betsoft\BetsoftLiveClient;

/**
 * Record whole rounds of a Betsoft slot into its outcome library (`betsoft_rounds`).
 *
 *   php artisan betsoft:sample gold_diggers --rounds=3000
 *
 * Enchanted's golden keys stay from round to round: a round started with some goes
 * into their own mode (keys:1, keys:2).
 *
 * @extends SampleOnSharedSessions<BetsoftLiveClient>
 */
class BetsoftSampleCommand extends SampleOnSharedSessions
{
    protected $description = 'Record demo rounds of a Betsoft slot into its outcome library';

    public function __construct()
    {
        $this->signature = 'betsoft:sample {game : Betboy game id or name (gold_diggers, "Gold Diggers")}'.self::sharedOptions();
        parent::__construct();
    }

    protected function library(): BetsoftLibrary
    {
        return app(BetsoftLibrary::class);
    }

    protected static function connect(string $page): BetsoftLiveClient
    {
        $client = BetsoftLiveClient::fromPage($page);
        $client->open();

        return $client;
    }

    protected function store(string $key, string $mode, array $round): BetsoftRound
    {
        $keys = (int) $round['keys'];
        unset($round['keys']);

        return BetsoftRound::create(['game_key' => $key, 'mode' => $this->recordedMode($keys > 0 ? "keys:{$keys}" : $mode), 'created_at' => now()] + $round);
    }
}
