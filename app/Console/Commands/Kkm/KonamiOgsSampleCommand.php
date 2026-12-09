<?php

namespace App\Console\Commands\Kkm;

use App\Models\KonamiOgsRound;
use App\Services\GamePlay\Kkm\KonamiOgsLibrary;
use App\Services\GamePlay\Kkm\KonamiOgsLiveClient;
use App\Services\GamePlay\NetEnt\BetboySite;
use App\Services\GamePlay\Protocol\KonamiOgsProtocol;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Record whole rounds of a Konami "All Aboard" slot into its outcome library
 * (`konami_ogs_rounds`).
 *
 *   php artisan konami-ogs:sample allaboardgowest_knm --rounds=3000
 */
class KonamiOgsSampleCommand extends SampleBetboyRecordedGame
{
    protected $description = 'Record demo rounds of a Konami All Aboard slot into its outcome library';

    /** Keys a reply may carry (a new one: the replies may say what the recorder doesn't understand). */
    private const array KNOWN = ['betMultiplier', 'betMultiplierValue', 'cost', 'denom', 'denomValue', 'finalBalance', 'lines', 'matrix', 'matrix_info',
        'numLines', 'outer_matrix', 'preWinBalance', 'progWins', 'reelStartIndex', 'scatters', 'startingBalance', 'state', 'win', 'progressive',
        'allAboard', 'totalWin', 'freespins', 'totalFreespins', 'startMatrix', 'triggerResponse', 'actualMatrix'];

    public function __construct()
    {
        $this->signature = 'konami-ogs:sample {game : Betboy game id or name (allaboardgowest_knm, "All Aboard Go West")}'.self::commonOptions();
        parent::__construct();
    }

    protected function library(): KonamiOgsLibrary
    {
        return app(KonamiOgsLibrary::class);
    }

    protected function launch(BetboySite $betboy, string $key): KonamiOgsLiveClient
    {
        return self::open($betboy, $key);
    }

    public static function open(BetboySite $betboy, string $key): KonamiOgsLiveClient
    {
        $url = $betboy->launchUrl($key);
        $client = KonamiOgsLiveClient::fromPage($url, Http::withUserAgent('Mozilla/5.0')->timeout(30)->get($url)->body());
        $client->open();

        return $client;
    }

    protected function store(string $key, string $mode, array $round): ?KonamiOgsRound
    {
        return self::keep($key, $round);
    }

    /** @param array{bet: int, win: int, feature: bool, steps: list<array{cmd: string, req: string, reply: string}>} $round */
    public static function keep(string $key, array $round): KonamiOgsRound
    {
        foreach ($round['steps'] as $s) {
            $r = (array) json_decode($s['reply'], true);
            if ($unknown = array_diff(array_keys($r), self::KNOWN)) {
                throw new RuntimeException('unknown reply: keys '.implode(',', $unknown).': '.mb_strimwidth($s['reply'], 0, 600));
            }
        }
        $last = (array) json_decode($round['steps'][count($round['steps']) - 1]['reply'], true);
        $doubled = KonamiOgsProtocol::scale($last, 2);
        if ((int) ($doubled['win'] ?? 0) !== 2 * (int) ($last['win'] ?? 0)) {
            throw new RuntimeException('unknown reply: win not scaled');
        }

        return KonamiOgsRound::create([
            'game_key' => $key, 'mode' => '', 'bet' => $round['bet'], 'win' => max(0, $round['win']),
            'feature' => $round['feature'], 'steps' => $round['steps'], 'created_at' => now(),
        ]);
    }
}
