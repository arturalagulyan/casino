<?php

namespace App\Console\Commands\Kkm;

use App\Models\MascotRound;
use App\Services\GamePlay\Kkm\MascotLibrary;
use App\Services\GamePlay\Kkm\MascotLiveClient;
use App\Services\GamePlay\NetEnt\BetboySite;
use App\Services\GamePlay\Protocol\MascotProtocol;
use RuntimeException;

/**
 * Record whole rounds of a Mascot slot into its outcome library (`mascot_rounds`),
 * a bought feature's into its own mode (`regular:<id>`).
 *
 *   php artisan mascot:sample hello_win --rounds=3000
 *   php artisan mascot:sample hello_win --rounds=150 --mode=regular:0
 */
class MascotSampleCommand extends SampleBetboyRecordedGame
{
    protected $description = 'Record demo rounds of a Mascot slot into its outcome library';

    public function __construct()
    {
        $this->signature = 'mascot:sample {game : Betboy game id or name (hello_win, "Hello Win")}'.self::commonOptions().'
        {--gap=0.5 : Seconds between requests (Mascot\'s host rate-limits)}';
        parent::__construct();
    }

    protected function library(): MascotLibrary
    {
        return app(MascotLibrary::class);
    }

    protected function launch(BetboySite $betboy, string $key): MascotLiveClient
    {
        MascotLiveClient::$gap = (float) $this->option('gap');

        return self::open($betboy, $key);
    }

    public static function open(BetboySite $betboy, string $key): MascotLiveClient
    {
        $client = MascotLiveClient::launch($betboy->launchUrl($key));
        $client->open();

        return $client;
    }

    protected function store(string $key, string $mode, array $round): ?MascotRound
    {
        return self::keep($key, $mode, $round);
    }

    /** @param array{bet: int, win: int, feature: bool, steps: list<array{cmd: string, req: string, reply: string}>} $round */
    public static function keep(string $key, string $mode, array $round): MascotRound
    {
        $shown = 0;
        // replies are served as recorded (money scaled): what the player is shown winning must be what was paid
        $sum = 0;   // respins (Easter Luck) show each step's win on its own: the round's is their sum
        foreach ($round['steps'] as $s) {
            $r = (array) json_decode($s['reply'], true);
            $shown = max($shown, (int) ($r['totalWin'] ?? 0), (int) ($r['freespins']['win'] ?? 0), (int) ($r['bonus']['win'] ?? 0));
            $sum += (int) ($r['win'] ?? 0);
        }
        // older pick-'em (Benny's): the trigger spin's line win is paid on top of the bonus's own total
        $first = (int) (((array) json_decode($round['steps'][0]['reply'], true))['totalWin'] ?? 0);
        $bonus = (int) ($r['bonus']['win'] ?? 0);
        if ($shown !== $round['win'] && $sum !== $round['win'] && ! (count($round['steps']) > 1 && $first > 0 && $first + $bonus === $round['win'])) {
            throw new RuntimeException("unknown reply: round paid {$round['win']}, its replies show {$shown}: ".mb_strimwidth($round['steps'][count($round['steps']) - 1]['reply'], 0, 600));
        }
        $last = (array) json_decode($round['steps'][count($round['steps']) - 1]['reply'], true);
        if ((int) (MascotProtocol::scale($last, 3)['totalWin'] ?? 0) !== 3 * (int) ($last['totalWin'] ?? 0)) {
            throw new RuntimeException('unknown reply: win not scaled');
        }

        return MascotRound::create([
            'game_key' => $key, 'mode' => $mode, 'bet' => $round['bet'], 'win' => max(0, $round['win']),
            'feature' => $round['feature'], 'steps' => $round['steps'], 'created_at' => now(),
        ]);
    }
}
