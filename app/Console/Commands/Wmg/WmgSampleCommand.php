<?php

namespace App\Console\Commands\Wmg;

use App\Console\Commands\Kkm\SampleBetboyRecordedGame;
use App\Models\WmgRound;
use App\Services\GamePlay\NetEnt\BetboySite;
use App\Services\GamePlay\Wmg\WmgLibrary;
use App\Services\GamePlay\Wmg\WmgLiveClient;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/**
 * Record whole rounds of a WMG slot into its outcome library (`wmg_rounds`).
 *
 *   php artisan wmg:sample cashbunny_wmg --rounds=3000
 */
class WmgSampleCommand extends SampleBetboyRecordedGame
{
    protected $description = 'Record demo rounds of a WMG slot into its outcome library';

    public function __construct()
    {
        $this->signature = 'wmg:sample {game : Betboy game id or name (cashbunny_wmg, "Cash Bunny")}'.self::commonOptions();
        parent::__construct();
    }

    protected function library(): WmgLibrary
    {
        return app(WmgLibrary::class);
    }

    protected function launch(BetboySite $betboy, string $key): WmgLiveClient
    {
        // --mode=bet<N>: rounds at another stake, kept apart (checking the evaluator, never served)
        return self::open($betboy, $key, preg_match('/^bet(\d+)$/', (string) $this->option('mode'), $m) ? (int) $m[1] : 25);
    }

    public static function open(BetboySite $betboy, string $key, int $bet = 25): WmgLiveClient
    {
        $url = $betboy->launchUrl($key);
        $html = Http::withUserAgent('Mozilla/5.0')->timeout(30)->get($url)->body();
        $client = WmgLiveClient::fromPage($url, $html, $bet);
        $client->open();
        $client->page = $html;
        File::ensureDirectoryExists(dirname(self::pageFile($key)));
        File::put(self::pageFile($key), $html);   // wmg:fetch mirrors from it: no launch of its own

        return $client;
    }

    /** Where the last launch page of a game is kept */
    public static function pageFile(string $key): string
    {
        return storage_path("app/game-fetch/.wmg-pages/{$key}.html");
    }

    protected function store(string $key, string $mode, array $round): WmgRound
    {
        return WmgRound::create([
            'game_key' => $key, 'mode' => $mode, 'bet' => $round['bet'], 'win' => max(0, $round['win']),
            'feature' => $round['feature'], 'steps' => $round['steps'], 'created_at' => now(),
        ]);
    }
}
