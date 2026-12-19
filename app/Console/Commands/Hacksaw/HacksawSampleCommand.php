<?php

namespace App\Console\Commands\Hacksaw;

use App\Console\Commands\Kkm\SampleBetboyRecordedGame;
use App\Models\HacksawRound;
use App\Services\GamePlay\Hacksaw\HacksawLibrary;
use App\Services\GamePlay\Hacksaw\HacksawLiveClient;
use App\Services\GamePlay\NetEnt\BetboySite;
use RuntimeException;

/**
 * Record whole rounds of a Hacksaw slot into its outcome library (`hacksaw_rounds`),
 * a bought bonus game's into its own mode (its bonusGameId).
 *
 *   php artisan hacksaw:sample magicpiggy_hs --rounds=3000
 *   php artisan hacksaw:sample magicpiggy_hs --rounds=200 --mode=freespins
 */
class HacksawSampleCommand extends SampleBetboyRecordedGame
{
    protected $description = 'Record demo rounds of a Hacksaw slot into its outcome library';

    public function __construct()
    {
        $this->signature = 'hacksaw:sample {game : Betboy game id or name (magicpiggy_hs, "Magic Piggy")}'.self::commonOptions().'
        {--choose= : At a choice a round offers, take this action (Le Pharaoh: lives)}';
        parent::__construct();
    }

    protected function library(): HacksawLibrary
    {
        return app(HacksawLibrary::class);
    }

    protected function launch(BetboySite $betboy, string $key): HacksawLiveClient
    {
        $client = self::open($betboy, $key);
        $client->choose = $this->option('choose') ?: null;

        return $client;
    }

    public static function open(BetboySite $betboy, string $key): HacksawLiveClient
    {
        $client = HacksawLiveClient::launch($betboy->launchUrl($key));
        $client->open();

        return $client;
    }

    protected function store(string $key, string $mode, array $round): ?HacksawRound
    {
        return self::keep($key, $mode, $round);
    }

    /**
     * The client takes a round's win from its last event's `awa`: that is what the
     * round pays here. Betboy's emulator now and then credits a few cents more or
     * less than its events show (Cursed Crypt's cursed free spins): such a round is
     * kept at the shown win, its replies' balances after the payout moved to match.
     *
     * @param  array{bet: int, win: int, feature: bool, steps: list<array{cmd: string, req: string, reply: string}>}  $round
     */
    public static function keep(string $key, string $mode, array $round): HacksawRound
    {
        $shown = null;
        foreach ($round['steps'] as $s) {
            $events = (array) (json_decode($s['reply'], true)['round']['events'] ?? []);
            if ($events !== []) {
                $shown = (int) (end($events)['awa'] ?? 0);
            }
        }
        if ($shown === null) {
            throw new RuntimeException('unknown reply: a round without events: '.mb_strimwidth($round['steps'][0]['reply'], 0, 600));
        }
        $diff = $shown - $round['win'];
        if ($diff !== 0) {
            if (abs($diff) > max(50, intdiv(abs($round['win']), 10))) {
                throw new RuntimeException("unknown reply: round paid {$round['win']}, its last event shows {$shown}: ".mb_strimwidth($round['steps'][0]['reply'], 0, 600));
            }
            $first = (int) (json_decode($round['steps'][0]['reply'], true)['accountBalance']['balance'] ?? 0);
            foreach ($round['steps'] as $i => $s) {
                $r = (array) json_decode($s['reply'], true);
                if ($i > 0 && isset($r['accountBalance']['balance']) && (int) $r['accountBalance']['balance'] !== $first) {
                    $r['accountBalance']['balance'] = (string) ((int) $r['accountBalance']['balance'] + $diff);
                    $round['steps'][$i]['reply'] = (string) json_encode($r, JSON_UNESCAPED_SLASHES);
                }
            }
            $round['win'] = $shown;
        }

        return HacksawRound::create([
            'game_key' => $key, 'mode' => $mode, 'bet' => $round['bet'], 'win' => max(0, $round['win']),
            'feature' => $round['feature'], 'steps' => $round['steps'], 'created_at' => now(),
        ]);
    }
}
