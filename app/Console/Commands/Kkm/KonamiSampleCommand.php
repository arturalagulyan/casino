<?php

namespace App\Console\Commands\Kkm;

use App\Models\KonamiRound;
use App\Services\GamePlay\Kkm\KonamiLibrary;
use App\Services\GamePlay\Kkm\KonamiLiveClient;
use App\Services\GamePlay\NetEnt\BetboySite;
use App\Services\GamePlay\Protocol\KonamiProtocol;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Record whole rounds of a Konami slot into its outcome library (`konami_rounds`).
 *
 *   php artisan konami:sample wonderrose_knm_html --rounds=3000
 */
class KonamiSampleCommand extends SampleBetboyRecordedGame
{
    protected $description = 'Record demo rounds of a Konami slot into its outcome library';

    public function __construct()
    {
        $this->signature = 'konami:sample {game : Betboy game id or name (wonderrose_knm_html, "Wonder Rose")}'.self::commonOptions();
        parent::__construct();
    }

    protected function library(): KonamiLibrary
    {
        return app(KonamiLibrary::class);
    }

    protected function launch(BetboySite $betboy, string $key): KonamiLiveClient
    {
        return self::open($betboy, $key);
    }

    public static function open(BetboySite $betboy, string $key): KonamiLiveClient
    {
        $url = $betboy->launchUrl($key);
        $html = Http::withUserAgent('Mozilla/5.0')->timeout(30)->get($url)->body();
        $client = KonamiLiveClient::fromPage($url, $html);
        $client->open();

        return $client;
    }

    protected function store(string $key, string $mode, array $round): ?KonamiRound
    {
        if ($mode === 'pool') {   // only a feature round whose free-game choice is short of recordings
            $choice = self::freeGameChoice($round['steps']);
            if ($choice === null || (self::freeGameChoices($key)[$choice] ?? 0) >= self::POOL_EACH) {
                return null;
            }
        }

        return self::keep($key, $round, $mode);
    }

    /** Recordings each free-game choice (Wonder Rose's 20/10/5 games) wants, for KonamiProtocol's swaps. */
    public const int POOL_EACH = 4;

    /** The free-game choice (`choose` index) a round made — null if none, or a pick-'em (its find is moved, not swapped). */
    public static function freeGameChoice(array $steps): ?int
    {
        foreach ($steps as $s) {
            $req = (array) (json_decode((string) $s['req'], true)[1] ?? []);
            if (($req['action'] ?? null) === 'choose' && is_int($req['index'] ?? null)) {
                return isset(json_decode((string) $s['reply'], true)['selections']) ? null : $req['index'];
            }
        }

        return null;
    }

    /**
     * Recordings of each free-game choice, in the library and the pool.
     *
     * @return array<int, int>
     */
    public static function freeGameChoices(string $key): array
    {
        $n = [];
        foreach (KonamiRound::query()->where('game_key', $key)->where('feature', true)->get(['steps']) as $r) {
            $c = self::freeGameChoice($r->steps);
            if ($c !== null) {
                $n[$c] = ($n[$c] ?? 0) + 1;
            }
        }

        return $n;
    }

    /** @param array{bet: int, win: int, feature: bool, steps: list<array{cmd: string, req: string, reply: string}>} $round */
    public static function keep(string $key, array $round, string $mode = ''): KonamiRound
    {
        $spin = (array) json_decode($round['steps'][0]['reply'], true);
        $last = (array) json_decode($round['steps'][count($round['steps']) - 1]['reply'], true);
        // what the replies show must be what the round paid (its balance moved by), or replaying them would mislead
        $shown = count($round['steps']) === 1 ? (int) ($spin['win'] ?? 0) : (int) ($last['_win'] ?? -1);
        if ($shown !== $round['win']) {
            throw new RuntimeException("unknown reply: round paid {$round['win']}, its replies show {$shown}: ".mb_strimwidth($round['steps'][count($round['steps']) - 1]['reply'], 0, 800));
        }
        // every amount the replies show is one KonamiProtocol::scale() scales
        $doubled = KonamiProtocol::scale($spin, 2);
        if ((int) ($doubled['win'] ?? 0) !== 2 * (int) ($spin['win'] ?? 0)) {
            throw new RuntimeException('unknown reply: spin win not scaled');
        }

        return KonamiRound::create([
            'game_key' => $key, 'mode' => $mode, 'bet' => $round['bet'], 'win' => max(0, $round['win']),
            'feature' => $round['feature'], 'steps' => $round['steps'], 'created_at' => now(),
        ]);
    }
}
