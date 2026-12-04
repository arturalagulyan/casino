<?php

namespace App\Console\Commands;

use App\Models\RplsRound;
use App\Services\GamePlay\Rpls\RplsLibrary;
use App\Services\GamePlay\Rpls\RplsLiveClient;
use App\Services\GamePlay\NetEnt\BetboySite;
use Illuminate\Console\Command;
use Throwable;

/**
 * Record whole rounds of an Aristocrat slot on the rpls client (Pompeii, Wild Splash) into its outcome
 * library (`rpls_rounds`), played on Betboy DEMO sessions (fun money —
 * never the account's) at 1 a line / reel. A session running low is swapped for a fresh
 * one. Resumable: it only adds rounds.
 *
 *   php artisan rpls:sample pompeii --rounds=3000
 */
class RplsSampleCommand extends Command
{
    protected $signature = 'rpls:sample
        {game : Betboy game id or name (pompeii, "Pompeii")}
        {--rounds=1000 : Rounds to record}
        {--pace=10 : Milliseconds between rounds}
        {--betboy-token= : Betboy AuthByToken token (default: BETBOY_TOKEN)}';

    protected $description = 'Record demo rounds of an Aristocrat slot on the rpls client into its outcome library';

    public function handle(BetboySite $betboy, RplsLibrary $library): int
    {
        $betboy->withToken($this->option('betboy-token') ?: null);
        $game = $betboy->game((string) $this->argument('game'));
        $key = (string) $game['stringId'];
        $target = (int) $this->option('rounds');
        $client = null;
        $done = $errors = $sessions = 0;

        while ($done < $target && $errors < 30) {
            try {
                if ($client === null || $client->balance() < $client->stake()) {
                    $client = RplsLiveClient::launch($betboy, $key);
                    $client->open();
                    $sessions++;
                }
                usleep((int) $this->option('pace') * 1000);
                if (self::store($key, $client->stake(), $client->round()) === null) {
                    continue;   // a round Betboy showed but never credited
                }
                if (++$done % 250 === 0) {
                    $this->line("  {$done} rounds recorded");
                }
            } catch (Throwable $e) {
                $errors++;
                $this->warn('  '.mb_strimwidth($e->getMessage(), 0, 300, '…').' — new session');
                $client = null;
                if (str_contains($e->getMessage(), 'unknown reply keys')) {
                    break;
                }
                sleep(min(30, $errors));
            }
        }
        $library->forget($key);
        $s = $library->stats($key);
        $this->info(sprintf('%d rounds recorded on %d demo session(s), %d error(s) — library now %d rounds, return %.2f%%, %d with features',
            $done, $sessions, $errors, $s['rounds'], $s['rtp'], $s['features']));

        return $errors >= 30 || $done < $target ? self::FAILURE : self::SUCCESS;
    }

    /**
     * The round, stored (the live client checked its win against the balance).
     *
     * @param  array{win: int, cost: int, steps: list<array{cmd: string, req: string, reply: string}>}  $round
     */
    public static function store(string $key, int $stake, array $round): ?RplsRound
    {
        return RplsRound::create([
            'game_key' => $key, 'bet' => $round['cost'], 'win' => max(0, $round['win']),
            'feature' => ! empty(json_decode($round['steps'][0]['reply'], true)['result']['spin']['freegames']), 'steps' => $round['steps'], 'created_at' => now(),
        ]);
    }
}
