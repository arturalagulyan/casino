<?php

namespace App\Console\Commands;

use App\Models\PlaysonRound;
use App\Services\GamePlay\NetEnt\BetboySite;
use App\Services\GamePlay\Playson\PlaysonLibrary;
use App\Services\GamePlay\Playson\PlaysonLiveClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Record whole rounds of a Playson slot into its outcome library
 * (`playson_rounds`), played on Betboy DEMO sessions (fun credits — never the
 * account's money) at the game's smallest coin. A session running low on fun
 * credits is swapped for a fresh one. Resumable: it only adds rounds.
 *
 *   php artisan playson:sample burning_wins_ps_html --rounds=3000
 */
class PlaysonSampleCommand extends Command
{
    protected $signature = 'playson:sample
        {game : Betboy game id or name (burning_wins_ps_html, "Burning Wins")}
        {--rounds=1000 : Rounds to record}
        {--pace=20 : Milliseconds between rounds}
        {--betboy-token= : Betboy AuthByToken token (default: BETBOY_TOKEN)}';

    protected $description = 'Record demo rounds of a Playson slot into its outcome library';

    public function handle(BetboySite $betboy, PlaysonLibrary $library): int
    {
        $betboy->withToken($this->option('betboy-token') ?: null);
        $game = $betboy->game((string) $this->argument('game'));
        $key = (string) $game['stringId'];
        $target = (int) $this->option('rounds');
        $client = null;
        $done = $errors = $sessions = 0;

        while ($done < $target && $errors < 30) {
            try {
                // a round never costs more than its bet: spend the session down (Betboy limits launches)
                if ($client === null || $client->credit() < 2 * $client->stakes[0] * max(1, $client->mult)) {
                    $client?->close();
                    $client = self::launch($betboy, $key);
                    $sessions++;
                }
                usleep((int) $this->option('pace') * 1000);
                self::store($key, $client, $client->round($client->stakes[0]));
                if (++$done % 250 === 0) {
                    $this->line("  {$done} rounds recorded");
                }
            } catch (Throwable $e) {
                $errors++;
                $this->warn('  '.mb_strimwidth($e->getMessage(), 0, 200, '…').' — new session');
                $client?->close();
                $client = null;
                sleep(min(30, $errors));
            }
        }
        $client?->close();
        $library->forget($key);
        $s = $library->stats($key);
        $this->info(sprintf('%d rounds recorded on %d demo session(s), %d error(s) — library now %d rounds, return %.2f%%, %d with features',
            $done, $sessions, $errors, $s['rounds'], $s['rtp'], $s['features']));

        return $errors >= 30 ? self::FAILURE : self::SUCCESS;
    }

    /** A fresh demo session, opened (connect + reconnect). */
    public static function launch(BetboySite $betboy, string $key): PlaysonLiveClient
    {
        $url = $betboy->launchUrl($key);
        $html = Http::withUserAgent('Mozilla/5.0')->timeout(30)->get($url)->body();
        $client = PlaysonLiveClient::fromPage($url, $html);
        $client->open();

        return $client;
    }

    /** @param array{start_credit: int, steps: list<array{cmd: string, req: string, reply: string}>, choice: ?int} $round */
    public static function store(string $key, PlaysonLiveClient $client, array $round): PlaysonRound
    {
        $bet = $client->stakes[0] * $client->mult;
        $end = PlaysonLiveClient::cash((string) end($round['steps'])['reply']) ?? $round['start_credit'] - $bet;

        return PlaysonRound::create([
            'game_key' => $key, 'bet_cents' => $bet,
            // what the round paid: the credit it ended on, less the credit before the bet
            'win_cents' => max(0, $end - $round['start_credit'] + $bet),
            'feature' => count($round['steps']) > 1, 'choice' => $round['choice'],
            'start_credit' => $round['start_credit'], 'steps' => $round['steps'], 'created_at' => now(),
        ]);
    }
}
