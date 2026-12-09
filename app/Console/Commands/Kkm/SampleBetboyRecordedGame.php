<?php

namespace App\Console\Commands\Kkm;

use App\Services\GamePlay\Kkm\RoundLibrary;
use App\Services\GamePlay\NetEnt\BetboySite;
use Illuminate\Console\Command;
use Throwable;

/**
 * Record whole rounds of a Betboy game into its outcome library, played on
 * Betboy DEMO sessions (fun credits — never the account's money) at the
 * game's smallest stake. A session running low on fun credits is swapped for
 * a fresh one. Resumable: it only adds rounds. One subclass per family.
 *
 * A subclass's live client offers: balance(), stake(), round(string $mode).
 */
abstract class SampleBetboyRecordedGame extends Command
{
    /** Errors before the recorder gives up (each drops a round: many would bias the library). */
    protected const int MAX_ERRORS = 10;

    abstract protected function library(): RoundLibrary;

    /** A fresh demo session, opened. */
    abstract protected function launch(BetboySite $betboy, string $key): object;

    /**
     * Store a round the client played — null when it is not one to serve.
     *
     * @param  array{bet: int, win: int, steps: list<array{cmd: string, req: string, reply: string}>, feature?: bool}  $round
     */
    abstract protected function store(string $key, string $mode, array $round): ?object;

    /** Whether the session can afford another round. */
    protected function affordable(object $client, string $mode): bool
    {
        return $client->balance() >= $client->stake($mode);
    }

    public function handle(BetboySite $betboy): int
    {
        $betboy->withToken($this->option('betboy-token') ?: null);
        $game = $betboy->game((string) $this->argument('game'));
        $key = (string) $game['stringId'];
        $mode = (string) ($this->option('mode') ?? '');
        $target = (int) $this->option('rounds');
        $library = $this->library();
        $client = null;
        $done = $errors = $sessions = $skipped = 0;

        while ($done < $target && $errors < static::MAX_ERRORS) {
            try {
                if ($client === null || ! $this->affordable($client, $mode)) {
                    $client = $this->launch($betboy, $key);
                    $sessions++;
                }
                usleep((int) $this->option('pace') * 1000);
                if ($this->store($key, $mode, $client->round($mode)) === null) {
                    if (++$skipped > 40000) {   // what it waits for never comes
                        $this->warn('  40000 rounds played, none to keep — giving up');
                        break;
                    }

                    continue;
                }
                if (++$done % 250 === 0) {
                    $this->line("  {$done} rounds recorded");
                }
            } catch (Throwable $e) {
                $errors++;
                $this->warn('  '.mb_strimwidth($e->getMessage(), 0, 400, '…').' — new session');
                $client = null;
                if (str_contains($e->getMessage(), 'unknown reply')) {
                    break;
                }
                sleep(min(30, $errors));
            }
        }
        $library->forget($key, $mode);
        $s = $library->stats($key, $mode);
        $this->info(sprintf('%d rounds recorded on %d demo session(s), %d error(s) — library now %d rounds, return %.2f%%, %d with features',
            $done, $sessions, $errors, $s['rounds'], $s['rtp'], $s['features']));

        return $done < $target ? self::FAILURE : self::SUCCESS;
    }

    protected static function commonOptions(): string
    {
        return '
        {--rounds=1000 : Rounds to record}
        {--mode= : Library mode (a bought feature) to record}
        {--pace=10 : Milliseconds between rounds}
        {--betboy-token= : Betboy AuthByToken token (default: BETBOY_TOKEN)}';
    }
}
