<?php

namespace App\Console\Commands;

use App\Models\IgrosoftRound;
use App\Services\GamePlay\Igrosoft\IgrosoftLibrary;
use App\Services\GamePlay\Igrosoft\IgrosoftLiveClient;
use App\Services\GamePlay\NetEnt\BetboySite;
use App\Services\GamePlay\Protocol\IgrosoftProtocol;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Record whole rounds of an Igrosoft slot into its outcome library
 * (`igrosoft_rounds`), played on Betboy DEMO sessions (fun credits — never the
 * account's money) at 1 credit a line on every line. A session running low on
 * fun credits is swapped for a fresh one. Resumable: it only adds rounds.
 *
 *   php artisan igrosoft:sample crazy_monkey_original_html --rounds=3000
 */
class IgrosoftSampleCommand extends Command
{
    protected $signature = 'igrosoft:sample
        {game : Betboy game id or name (crazy_monkey_original_html, "Crazy Monkey")}
        {--rounds=1000 : Rounds to record}
        {--pace=10 : Milliseconds between rounds}
        {--betboy-token= : Betboy AuthByToken token (default: BETBOY_TOKEN)}';

    protected $description = 'Record demo rounds of an Igrosoft slot into its outcome library';

    /** reply keys a round may carry — anything else stops the recorder (a reply shape not served yet) */
    public const array KNOWN = ['args', 'cmd', 'time', 'TotalBet', 'LastBet', 'LastLines', 'Reels', 'Win', 'LineWins',
        'RiskCard', 'RiskHistory', 'Amount', 'Credit', 'Denomination', 'NetPosition', 'RawCredit', 'Fuse',
        'BonusWins', 'Bonus1Wins', 'Bonus2Wins', 'NeedBonus2', 'FreeGames', 'FreeGamesCnt', 'SuperWin',
        'SuperKey', 'SuperKeyPresent', 'Bonus1Accums'];

    public function handle(BetboySite $betboy, IgrosoftLibrary $library): int
    {
        $betboy->withToken($this->option('betboy-token') ?: null);
        $game = $betboy->game((string) $this->argument('game'));
        $key = (string) $game['stringId'];
        $target = (int) $this->option('rounds');
        $client = null;
        $done = $errors = $sessions = 0;

        while ($done < $target && $errors < 30) {
            try {
                if ($client === null || $client->credit() < $client->lines()) {
                    $client = self::launch($betboy, $key);
                    $sessions++;
                }
                usleep((int) $this->option('pace') * 1000);
                if (self::store($key, $client->round()) === null) {
                    continue;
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

    /** A fresh demo session, opened (init). */
    public static function launch(BetboySite $betboy, string $key): IgrosoftLiveClient
    {
        $url = $betboy->launchUrl($key);
        $html = Http::withUserAgent('Mozilla/5.0')->timeout(30)->get($url)->body();
        $client = IgrosoftLiveClient::fromPage($url, $html);
        $client->open();

        return $client;
    }

    /**
     * The round, stored — or null when it is not one to serve: Garage played with
     * a full key (its super game then offers a key-only pick; we keep our own meter
     * and never offer it, see IgrosoftProtocol::start).
     *
     * @param  array{start_credit: int, win: int, steps: list<array{cmd: string, req: string, reply: string}>}  $round
     */
    public static function store(string $key, array $round): ?IgrosoftRound
    {
        $start = (array) json_decode($round['steps'][0]['reply'], true);
        if (! empty($start['SuperKeyPresent'])) {
            return null;
        }
        $unknown = array_diff(array_keys($start), self::KNOWN);
        if ($unknown !== []) {
            throw new \RuntimeException('unknown reply keys '.implode(',', $unknown).': '.mb_strimwidth($round['steps'][0]['reply'], 0, 1500));
        }
        $feature = count($round['steps']) > 1 || ! empty($start['FreeGames'])
            || collect(['BonusWins', 'Bonus1Wins', 'Bonus2Wins'])->contains(function (string $k) use ($start): bool {
                $paid = false;   // any entry paid, flat or in rows (Pirate)
                $list = (array) ($start[$k] ?? []);
                array_walk_recursive($list, function ($v, $f) use (&$paid) { $paid = $paid || ($f === 'Win' && $v > 0); });

                return $paid;
            });
        // the round's whole win must be what the replies show, or replaying them would mislead —
        // and what IgrosoftProtocol::onLines() makes of them (it serves fewer lines from them)
        [, $formula] = IgrosoftProtocol::onLines($start, (int) $start['TotalBet'], (int) $start['TotalBet']);
        $shown = (int) ($start['Win'] ?? 0);
        foreach (array_slice($round['steps'], 1) as $step) {
            $r = (array) json_decode($step['reply'], true);
            $shown += (int) (is_array($r['SuperWin'] ?? null) ? ($r['SuperWin']['Win'] ?? 0) : ($r['SuperWin'] ?? $r['Win'] ?? 0));
        }
        if ($formula !== (int) ($start['Win'] ?? 0)) {
            file_put_contents(storage_path("logs/igrosoft-unknown-{$key}.json"), $round['steps'][0]['reply']);
            throw new \RuntimeException("unknown reply keys? onLines() makes {$formula} of Win {$start['Win']}: ".mb_strimwidth($round['steps'][0]['reply'], 0, 1500));
        }
        if ($shown !== $round['win']) {
            throw new \RuntimeException("round paid {$round['win']} credits, its replies show {$shown}: ".mb_strimwidth(json_encode($round['steps']) ?: '', 0, 1500));
        }

        return IgrosoftRound::create([
            'game_key' => $key, 'bet' => (int) $start['TotalBet'], 'win' => max(0, $round['win']),
            'feature' => $feature, 'steps' => $round['steps'], 'created_at' => now(),
        ]);
    }
}
