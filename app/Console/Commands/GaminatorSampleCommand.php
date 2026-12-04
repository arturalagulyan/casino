<?php

namespace App\Console\Commands;

use App\Models\GaminatorRound;
use App\Services\GamePlay\Gaminator\GaminatorLibrary;
use App\Services\GamePlay\Gaminator\GaminatorLiveClient;
use App\Services\GamePlay\NetEnt\BetboySite;
use App\Services\GamePlay\Protocol\GaminatorProtocol;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Record whole rounds of a Gaminator slot into its outcome library
 * (`gaminator_rounds`), played on Betboy DEMO sessions (fun money — never the
 * account's) at 1 cent a line on every line. A session running low is swapped
 * for a fresh one. Resumable: it only adds rounds.
 *
 *   php artisan gaminator:sample book_of_ra_classic_html --rounds=3000
 */
class GaminatorSampleCommand extends Command
{
    protected $signature = 'gaminator:sample
        {game : Betboy game id or name (book_of_ra_classic_html, "Book of Ra classic")}
        {--rounds=1000 : Rounds to record}
        {--pace=10 : Milliseconds between rounds}
        {--betboy-token= : Betboy AuthByToken token (default: BETBOY_TOKEN)}';

    protected $description = 'Record demo rounds of a Gaminator slot into its outcome library';

    /** reply keys a spin may carry — anything else stops the recorder (a reply shape not served yet) */
    public const array KNOWN = ['betlines', 'coinsperline', 'field', 'win', 'linesDetail', 'balance', 'scatterWin', 'scatters',
        'freespins', 'freespins_win', 'freespins_left', 'freespins_played', 'special', 'fillReels', 'reelsLines', 'reelsLinesWin',
        'overlayWilds', 'chests', 'mult', 'respinReel', 'initialWin', 'multPos',
        'locks', 'magic_stick', 'bonus', 'dragon'];

    public function handle(BetboySite $betboy, GaminatorLibrary $library): int
    {
        $betboy->withToken($this->option('betboy-token') ?: null);
        $game = $betboy->game((string) $this->argument('game'));
        $key = (string) $game['stringId'];
        $target = (int) $this->option('rounds');
        $client = null;
        $done = $errors = $sessions = 0;

        while ($done < $target && $errors < 30) {
            try {
                if ($client === null || $client->balance() < $client->lines()) {
                    $client = self::launch($betboy, $key);
                    $sessions++;
                }
                usleep((int) $this->option('pace') * 1000);
                self::store($key, $client->lines(), $client->round());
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

    /** A fresh demo session, opened (init). Betboy's launch page is the client itself. */
    public static function launch(BetboySite $betboy, string $key): GaminatorLiveClient
    {
        $html = Http::withUserAgent('Mozilla/5.0')->timeout(30)->get($betboy->launchUrl($key))->body();
        $client = GaminatorLiveClient::fromPage($html);
        $client->open();

        return $client;
    }

    /** @param array{win: int, steps: list<array{cmd: string, req: string, reply: string}>} $round */
    public static function store(string $key, int $lines, array $round): GaminatorRound
    {
        $replies = array_map(fn (array $s) => (array) (json_decode($s['reply'], true)['params'] ?? []), $round['steps']);
        foreach ($replies as $r) {
            $unknown = array_diff(array_keys($r), self::KNOWN);
            if ($unknown !== []) {
                $dump = storage_path("logs/gaminator-unknown-{$key}.json");
                file_put_contents($dump, json_encode($round['steps']));
                throw new \RuntimeException('unknown reply keys '.implode(',', $unknown)." (round in {$dump})");
            }
        }
        // what the replies show must be what the round paid, and what onLines() makes of
        // them on every line (it serves fewer lines from them)
        [$ours, $total] = GaminatorProtocol::onLines($replies, $lines, $lines);
        $shown = array_map(fn (array $r) => (int) $r['win'], $replies);
        if (array_map(fn (array $r) => (int) $r['win'], $ours) !== $shown || $total !== $round['win']) {   // (a respun spin's win is not the round's)
            $dump = storage_path("logs/gaminator-unknown-{$key}.json");
            file_put_contents($dump, json_encode($round['steps']));
            throw new \RuntimeException("unknown reply keys? onLines() makes {$total} of a round that paid {$round['win']} (replies show "
                .array_sum($shown).") — round in {$dump}");
        }

        return GaminatorRound::create([
            'game_key' => $key, 'bet' => $lines, 'win' => max(0, $round['win']),
            'feature' => count($round['steps']) > 1, 'steps' => $round['steps'], 'created_at' => now(),
        ]);
    }
}
