<?php

namespace App\Console\Commands\Relax;

use App\Console\Commands\Kkm\SampleBetboyRecordedGame;
use App\Models\RelaxRound;
use App\Services\GamePlay\NetEnt\BetboySite;
use App\Services\GamePlay\Protocol\RelaxProtocol;
use App\Services\GamePlay\Relax\RelaxLibrary;
use App\Services\GamePlay\Relax\RelaxLiveClient;
use App\Services\GamePlay\Relax\RelaxMirror;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Record whole rounds of a Relax slot into its outcome library (`relax_rounds`),
 * a bought feature's into its own mode (`buy`, or the feature's mode: lite1, 0…).
 *
 *   php artisan relax:sample moneytrain2_rg --rounds=3000
 *   php artisan relax:sample moneytrain3_rg --rounds=200 --mode=super
 *
 * `--calibrate=<bet level>` records at that bet instead, into mode `~cal[:<mode>]`
 * (never served): what tells the money fields of a reply from the rest
 * ({@see RelaxProtocol::classify}).
 */
class RelaxSampleCommand extends SampleBetboyRecordedGame
{
    /** (Betboy's host filters bursts; a filtered launch costs a launch, so more patience.) */
    protected const int MAX_ERRORS = 25;

    protected $description = 'Record demo rounds of a Relax slot into its outcome library';

    public function __construct()
    {
        $this->signature = 'relax:sample {game : Betboy game id or name (moneytrain2_rg, "Money Train 2")}'.self::commonOptions().'
        {--choose= : At a choice a round offers, take this one (pick:5, gamble); default: one at random}
        {--calibrate= : Record at this bet level (cents) into mode ~cal[:<mode>]}';
        parent::__construct();
    }

    protected function library(): RelaxLibrary
    {
        return app(RelaxLibrary::class);
    }

    protected function launch(BetboySite $betboy, string $key): RelaxLiveClient
    {
        $client = self::open($betboy, $key);
        $client->choose = $this->option('choose') ?: null;
        if ($this->option('calibrate')) {
            $client->betLevel = (int) $this->option('calibrate');
        }

        return $client;
    }

    public static function open(BetboySite $betboy, string $key): RelaxLiveClient
    {
        $client = RelaxLiveClient::launch($betboy->launchUrl($key));
        $client->open();
        if (preg_match('#buyFeature:!0,[^)]{0,80}\bmode:#', (string) self::bundle($client))) {
            $client->modeField = 'mode';
        }

        return $client;
    }

    /** The client's bundle.js, for what it sends (cached per game). */
    public static function bundle(RelaxLiveClient $client): ?string
    {
        static $cache = [];

        return $cache[$client->gameId] ??= (function () use ($client) {
            foreach (RelaxMirror::bundleUrls($client->page) as $url) {
                $r = Http::withUserAgent('Mozilla/5.0')->timeout(60)->get($url);
                if ($r->successful() && strlen($r->body()) > 10000) {
                    return $r->body();
                }
            }

            return null;
        })();
    }

    protected function store(string $key, string $mode, array $round): ?RelaxRound
    {
        if ($this->option('calibrate')) {
            $mode = '~cal'.($mode !== '' ? ":{$mode}" : '');
        }

        return self::keep($key, $mode, $round);
    }

    /**
     * A round pays what the balance got (its last reply's `win`, or more with free
     * spins / respins whose wins the game keeps apart). A round whose balance
     * moved otherwise is not kept (null).
     *
     * @param  array{bet: int, win: int, feature: bool, steps: list<array{cmd: string, req: string, reply: string}>}  $round
     */
    public static function keep(string $key, string $mode, array $round): ?RelaxRound
    {
        $last = (array) json_decode($round['steps'][count($round['steps']) - 1]['reply'], true);
        $shown = (int) ($last['win'] ?? -1);
        if ($shown < 0) {
            throw new RuntimeException('unknown reply: a round without a win: '.mb_strimwidth($round['steps'][0]['reply'], 0, 600));
        }
        // a round's win is what the balance got: its last reply's `win`, or more where the game
        // keeps its free spins' / respins' wins out of it (Dead Riders Trail: the client adds them)
        $sub = ! empty($last['freespins']) || ! empty($last['respins']) || ! empty($last['bonusRounds']);
        if ($round['win'] < 0 || ($round['win'] !== $shown && ! ($sub && $round['win'] > $shown))) {
            // the balance moved otherwise than the round shows (a request asked again?): not kept
            fwrite(STDERR, "  round paid {$round['win']}, its last reply shows win {$shown}: skipped\n");

            return null;
        }

        return RelaxRound::create([
            'game_key' => $key, 'mode' => $mode, 'bet' => $round['bet'], 'win' => max(0, $round['win']),
            'feature' => $round['feature'], 'steps' => $round['steps'], 'created_at' => now(),
        ]);
    }
}
