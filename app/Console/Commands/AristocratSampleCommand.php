<?php

namespace App\Console\Commands;

use App\Models\AristocratRound;
use App\Services\GamePlay\Aristocrat\AristocratLibrary;
use App\Services\GamePlay\Aristocrat\AristocratLiveClient;
use App\Services\GamePlay\NetEnt\BetboySite;
use Illuminate\Console\Command;
use Throwable;

/**
 * Record whole rounds of an Aristocrat slot (*_html, *_at) into its outcome
 * library (`aristocrat_rounds`), played on Betboy DEMO sessions (fun money —
 * never the account's) at bet 1. A session running low is swapped for a fresh
 * one. Resumable: it only adds rounds.
 *
 *   php artisan aristocrat:sample werewolf_wild_html --rounds=3000
 */
class AristocratSampleCommand extends Command
{
    protected $signature = 'aristocrat:sample
        {game : Betboy game id or name (werewolf_wild_html, "Werewolf Wild")}
        {--rounds=1000 : Rounds to record}
        {--pace=10 : Milliseconds between rounds}
        {--betboy-token= : Betboy AuthByToken token (default: BETBOY_TOKEN)}';

    protected $description = 'Record demo rounds of an Aristocrat slot into its outcome library';

    /** reply keys a gameSpin may carry — anything else stops the recorder (a reply shape not served yet) */
    public const array KNOWN = ['session', 'cmd', 'balance', 'win', 'symbols', 'winLines', 'freeSpin', 'features', 'hash', 'actionId',
        'isPickGameEnd', 'pick', 'detain_win', 'accumulatedBase', 'isFreeBet', 'freeBetLeftCount'];

    public function handle(BetboySite $betboy, AristocratLibrary $library): int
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
                    $client = AristocratLiveClient::launch($betboy, $key);
                    $client->open();
                    $sessions++;
                }
                usleep((int) $this->option('pace') * 1000);
                self::store($key, $client->round());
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

    /** @param array{win: int, cost: int, steps: list<array{cmd: string, req: string, reply: string}>} $round */
    public static function store(string $key, array $round): AristocratRound
    {
        $dump = storage_path("logs/aristocrat-unknown-{$key}.json");
        // (a gamePick's reply is the choice of free spins taken: it carries the pick)
        $replies = array_map(fn (array $s) => (array) (json_decode($s['reply'], true)['content'] ?? []),
            array_filter($round['steps'], fn (array $s) => $s['cmd'] === 'gameSpin'));
        foreach ($replies as $r) {
            $unknown = array_diff(array_keys($r), self::KNOWN);
            if ($unknown !== []) {   // (a choice of free spins is a gamePick step: its spins carry the pick)
                file_put_contents($dump, json_encode($round['steps']));
                throw new \RuntimeException('unknown reply keys '.implode(',', $unknown)." (round in {$dump})");
            }
        }
        // (the live client checks the replies' wins against the balance: a round costs the same every time)

        return AristocratRound::create([
            'game_key' => $key, 'bet' => $round['cost'], 'win' => max(0, $round['win']),
            'feature' => count($round['steps']) > 1, 'steps' => $round['steps'], 'created_at' => now(),
        ]);
    }
}
