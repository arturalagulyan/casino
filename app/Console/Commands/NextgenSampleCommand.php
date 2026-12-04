<?php

namespace App\Console\Commands;

use App\Models\NextgenRound;
use App\Services\GamePlay\Nextgen\NextgenLibrary;
use App\Services\GamePlay\Nextgen\NextgenLiveClient;
use App\Services\GamePlay\NetEnt\BetboySite;
use Illuminate\Console\Command;
use Throwable;

/**
 * Record whole rounds of an Aristocrat slot on NextGen's client into its outcome
 * library (`nextgen_rounds`), played on Betboy DEMO sessions (fun money —
 * never the account's) at 1 a line / reel. A session running low is swapped for a fresh
 * one. Resumable: it only adds rounds.
 *
 *   php artisan nextgen:sample zorro --rounds=3000
 */
class NextgenSampleCommand extends Command
{
    protected $signature = 'nextgen:sample
        {game : Betboy game id or name (zorro, "Zorro")}
        {--rounds=1000 : Rounds to record}
        {--pace=10 : Milliseconds between rounds}
        {--betboy-token= : Betboy AuthByToken token (default: BETBOY_TOKEN)}';

    protected $description = 'Record demo rounds of an Aristocrat slot on NextGen\'s client into its outcome library';

    /** Games whose feature pick is a choice (of free games): its options, picked at random when recording */
    public const array CHOICES = ['queen_of_the_nile_2_html' => 4, 'choy_sun_doa_html' => 5];

    public function handle(BetboySite $betboy, NextgenLibrary $library): int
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
                    $client = NextgenLiveClient::launch($betboy, $key);
                    $client->choices = self::CHOICES[$key] ?? null;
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
     * The round, stored — or null when it is not one to serve: Betboy now and then shows a
     * win it never credits (Zorro, a feature after the last free game) — such a round is left out.
     *
     * @param  array{win: int, cost: int, steps: list<array{cmd: string, req: string, reply: string}>}  $round
     */
    public static function store(string $key, int $stake, array $round): ?NextgenRound
    {
        $shown = 0;
        foreach ($round['steps'] as $st) {
            $shown = max($shown, (int) (NextgenLiveClient::parse($st['reply'])['TW'] ?? 0));
        }
        if ($shown !== $round['win']) {
            file_put_contents(storage_path("logs/nextgen-skipped-{$key}.jsonl"), json_encode($round)."\n", FILE_APPEND);

            return null;
        }

        return NextgenRound::create([
            'game_key' => $key, 'bet' => $round['cost'], 'win' => max(0, $round['win']),
            'feature' => count($round['steps']) > 1, 'steps' => $round['steps'], 'created_at' => now(),
        ]);
    }
}
