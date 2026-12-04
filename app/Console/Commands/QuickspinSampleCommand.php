<?php

namespace App\Console\Commands;

use App\Models\QuickspinRound;
use App\Services\GamePlay\Quickspin\QuickspinLibrary;
use App\Services\GamePlay\Quickspin\QuickspinLiveClient;
use App\Services\GamePlay\NetEnt\BetboySite;
use Illuminate\Console\Command;
use Throwable;

/**
 * Record whole rounds of a Quickspin slot into its outcome
 * library (`quickspin_rounds`), played on Betboy DEMO sessions (fun money —
 * never the account's) at the smallest legal bet. A session running low is swapped for a fresh
 * one. Resumable: it only adds rounds.
 *
 *   php artisan quickspin:sample qso_sevens --rounds=3000
 */
class QuickspinSampleCommand extends Command
{
    protected $signature = 'quickspin:sample
        {game : Betboy game id or name (qso_sevens, "Sevens High")}
        {--rounds=1000 : Rounds to record}
        {--mode= : The bet mode to record in (Hidden Valley 2 wild mode) — its library is <game>#<mode>}
        {--pace=10 : Milliseconds between rounds}
        {--betboy-token= : Betboy AuthByToken token (default: BETBOY_TOKEN)}';

    protected $description = 'Record demo rounds of a Quickspin slot into its outcome library';

    /** reply keys every play carries — others are noted in storage/logs/quickspin-keys.txt */
    public const array KNOWN = ['stats', 'grid', 'generations', 'ended', 'roundType', 'win', 'ba'];

    public function handle(BetboySite $betboy, QuickspinLibrary $library): int
    {
        $betboy->withToken($this->option('betboy-token') ?: null);
        $game = $betboy->game((string) $this->argument('game'));
        $key = (string) $game['stringId'];
        $mode = $this->option('mode') !== null ? (int) $this->option('mode') : null;
        $lib = $mode !== null ? "{$key}#{$mode}" : $key;
        $target = (int) $this->option('rounds');
        $client = null;
        $done = $errors = $sessions = 0;

        while ($done < $target && $errors < 5) {   // a failure that repeats fails the import: dropping its rounds would skew the library
            try {
                if ($client === null || $client->balance() < $client->stake()) {
                    $client = QuickspinLiveClient::launch($betboy, $key);
                    $client->mode = $mode;
                    $client->open();
                    $sessions++;
                }
                usleep((int) $this->option('pace') * 1000);
                self::store($lib, $client->stake(), $client->round());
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
        $library->forget($lib);
        $s = $library->stats($lib);
        $this->info(sprintf('%d rounds recorded on %d demo session(s), %d error(s) — library now %d rounds, return %.2f%%, %d with features',
            $done, $sessions, $errors, $s['rounds'], $s['rtp'], $s['features']));

        return $errors >= 5 || $done < $target ? self::FAILURE : self::SUCCESS;
    }

    /**
     * A round with a feature: more than one play, or a reply carrying one settled in it
     * (free spins, respins, bonus rounds, jackpot spins).
     *
     * @param  list<array<string, mixed>>  $replies
     */
    public static function feature(array $replies): bool
    {
        if (count($replies) > 1) {
            return true;
        }
        // at any depth: Crystal Queen, Big Bad Wolf, Sevens High settle free spins inside a generation
        $has = function (array $node) use (&$has): bool {
            foreach ($node as $k => $v) {
                if (is_string($k) && in_array($k, ['freespins', 'freeSpins', 'respins', 'bonusRounds', 'bonus', 'jpspins', 'bonusGame', 'picks', 'luckywheel'], true) && ! empty($v)) {
                    return true;
                }
                if (is_array($v) && $has($v)) {
                    return true;
                }
            }

            return false;
        };
        foreach ($replies as $r) {
            if ($has($r)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The money in a reply's winnings, at any depth ("bonus" / "freespins" entries count spins).
     *
     * @param  array<mixed>  $node
     */
    public static function winnings(array $node): int
    {
        $sum = 0;
        foreach ($node as $k => $v) {
            if ($k === 'winnings' && is_array($v)) {
                foreach ($v as $w) {
                    if (is_array($w) && isset($w[2]) && is_numeric($w[2]) && ! in_array($w[0] ?? null, ['bonus', 'freespins'], true)) {
                        $sum += (int) $w[2];
                    }
                }
            } elseif (is_array($v)) {
                $sum += self::winnings($v);
            }
        }

        return $sum;
    }

    /** @param array{win: int, steps: list<array{cmd: string, req: string, reply: string}>} $round */
    public static function store(string $key, int $stake, array $round): QuickspinRound
    {
        $dump = storage_path("logs/quickspin-unknown-{$key}.json");
        $replies = array_map(fn (array $s) => (array) json_decode($s['reply'], true), $round['steps']);
        // replies vary game by game: new keys are let through (QuickspinProtocol::scale() scales every
        // key naming a win) and listed, for a look
        foreach ($replies as $r) {
            $unknown = array_diff(array_keys($r), self::KNOWN);
            if ($unknown !== []) {
                $seen = storage_path('logs/quickspin-keys.txt');
                $have = is_file($seen) ? file($seen, FILE_IGNORE_NEW_LINES) : [];
                foreach ($unknown as $k) {
                    if (! in_array("{$key} {$k}", $have, true)) {
                        file_put_contents($seen, "{$key} {$k}\n", FILE_APPEND);
                        $have[] = "{$key} {$k}";
                    }
                }
            }
        }
        // the round's last reply shows its whole win: it must be what the round paid
        // (Hidden Valley 2 shows only the base win there: its bonus spins' winnings add up to the rest)
        $shown = (int) (end($replies)['win'] ?? 0);
        if ($shown !== $round['win'] && self::winnings(end($replies)) !== $round['win']) {
            file_put_contents($dump, json_encode($round['steps']));
            throw new \RuntimeException("unknown reply keys? the last reply shows {$shown} of a round that paid {$round['win']} — round in {$dump}");
        }

        return QuickspinRound::create([
            'game_key' => $key, 'bet' => $stake, 'win' => max(0, $round['win']),
            'feature' => self::feature($replies), 'steps' => $round['steps'], 'created_at' => now(),
        ]);
    }
}
