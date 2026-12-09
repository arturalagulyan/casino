<?php

namespace App\Console\Commands\Kkm;

use App\Models\KajotRound;
use App\Services\GamePlay\Kkm\KajotLibrary;
use App\Services\GamePlay\Kkm\KajotLiveClient;
use App\Services\GamePlay\NetEnt\BetboySite;
use App\Services\GamePlay\Protocol\KajotProtocol;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Record whole rounds of a Kajot slot into its outcome library (`kajot_rounds`).
 *
 *   php artisan kajot:sample vikings_kjt_html --rounds=3000
 */
class KajotSampleCommand extends SampleBetboyRecordedGame
{
    protected $description = 'Record demo rounds of a Kajot slot into its outcome library';

    /** result keys a round may carry — anything else stops the recorder (a reply shape not served yet) */
    public const array KNOWN = ['reelMatrix', 'win', 'totalWin', 'SMMultiplier', 'bonusWin', 'credit', 'lineWins', 'position', 'bet',
        'lines_cnt', 'denominator', 'freeSpinNumber', 'freeSpinResults', 'gameSpecifics', 'serviceMenu'];

    public function __construct()
    {
        $this->signature = 'kajot:sample {game : Betboy game id or name (vikings_kjt_html, "Vikings")}'.self::commonOptions();
        parent::__construct();
    }

    protected function library(): KajotLibrary
    {
        return app(KajotLibrary::class);
    }

    protected function launch(BetboySite $betboy, string $key): KajotLiveClient
    {
        return self::open($betboy, $key);
    }

    public static function open(BetboySite $betboy, string $key): KajotLiveClient
    {
        $url = $betboy->launchUrl($key);
        $html = Http::withUserAgent('Mozilla/5.0')->timeout(30)->get($url)->body();
        $client = KajotLiveClient::fromPage($url, $html);
        $client->open();

        return $client;
    }

    protected function store(string $key, string $mode, array $round): ?KajotRound
    {
        return self::keep($key, $round);
    }

    /** @param array{bet: int, win: int, steps: list<array{cmd: string, req: string, reply: string}>} $round */
    public static function keep(string $key, array $round): ?KajotRound
    {
        $reply = (array) json_decode($round['steps'][0]['reply'], true);
        $result = (array) ($reply['result'] ?? []);
        if (KajotLiveClient::mysteryWin($result) > 0) {
            return null;   // a mystery win: paid, yet not in totalWin (the client shows) — rare, not served
        }
        $unknown = array_diff(array_keys($result), self::KNOWN);
        if ($unknown !== []) {
            throw new RuntimeException('unknown reply keys '.implode(',', $unknown).': '.mb_strimwidth($round['steps'][0]['reply'], 0, 1500));
        }
        // the round's win is its totalWin (KajotLiveClient checks it against the next balance) —
        // and the free spins' wins and the line wins must add up to it, or replaying it would mislead
        $parts = (int) ($result['win'] ?? 0) + (int) ($result['bonusWin'] ?? 0);
        foreach ((array) ($result['freeSpinResults'] ?? []) as $fs) {
            $parts += (int) ($fs['result']['win'] ?? 0);
        }
        if ($parts !== (int) $result['totalWin'] && (int) ($result['win'] ?? 0) !== (int) $result['totalWin']) {
            throw new RuntimeException("unknown reply: totalWin {$result['totalWin']}, its parts add to {$parts}: ".mb_strimwidth($round['steps'][0]['reply'], 0, 1500));
        }
        // the stake scales every win: the reply's wins must be ones KajotProtocol::scale() scales
        $doubled = KajotProtocol::scale($result, 2.0);
        if ((int) $doubled['totalWin'] !== 2 * (int) $result['totalWin']) {
            throw new RuntimeException('unknown reply: totalWin not scaled');
        }

        return KajotRound::create([
            'game_key' => $key, 'mode' => '', 'bet' => $round['bet'], 'win' => max(0, $round['win']),
            'feature' => ! empty($result['freeSpinResults']) || (int) ($result['bonusWin'] ?? 0) > 0,
            'steps' => $round['steps'], 'created_at' => now(),
        ]);
    }
}
