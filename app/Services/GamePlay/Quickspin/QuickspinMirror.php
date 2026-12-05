<?php

namespace App\Services\GamePlay\Quickspin;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Mirrors a Quickspin HTML5 client off Betboy's static host
 * (`https://static.joker-entry.link/qso/`). Its module manager loads the game
 * from code, so the list is what the page loads in headless Chromium
 * (resources/quickspin/capture.cjs: past the intro, a few spins). The bundle
 * keeps the host's layout:
 *
 *   index.html          the page (index2.html), its <base> named {{QS_ROOT}}qso/<game>/ and
 *                       its query string (SESSION = the game server, reels = reels.js)
 *                       {{QS_QUERY}} — play() fills them in
 *   qso/<game>/…        the game's modules, code and assets
 *   qso/qs-libs/…       the shared libraries
 *   qso/<game>/reels.js the session host's reels.php (`var initConfig={…}`), saved
 */
class QuickspinMirror
{
    public const string HOST = 'https://static.joker-entry.link/';

    private const int CONCURRENCY = 12;

    /**
     * Betboy's client bugs, fixed in the mirrored files: path (in the bundle) => [search => replace].
     * Mighty Arthur: the reel bridge knows only the strips' symbols plus BN/WR_R_n/WR_S_n, but the
     * random wilds (WR_RG) and WR_M stay on screen into the next spin — on the bottom row the bridge
     * finds no symbol for them and the reels never stop (free spins freeze).
     *
     * @var array<string, array<string, string>>
     */
    private const array CLIENT_FIXES = [
        'qso/qso_mightyarthur/game/js/mightyArthur.min.js' => [
            't.mightyArthur.symbols.SymbolId.WR_S_3])}' => 't.mightyArthur.symbols.SymbolId.WR_S_3,t.mightyArthur.symbols.SymbolId.WR_RG,t.mightyArthur.symbols.SymbolId.WR_M])}',
        ],
    ];

    private int $fetched = 0;

    /** @var list<string> */
    private array $missing = [];

    /** @var (callable(string): void)|null */
    private $progress;

    /**
     * @param  string  $launch  a fresh demo launch of the game (Betboy's page URL), for the capture
     * @param  string  $reels   the session host's reels.php
     * @return array{game: string, files: int, fetched: int, missing: list<string>}
     */
    public function mirror(string $launch, string $reels, string $outDir, ?callable $progress = null): array
    {
        $outDir = rtrim($outDir, '/');
        $this->progress = $progress;
        $this->fetched = 0;
        $this->missing = [];
        File::deleteDirectory($outDir);
        File::ensureDirectoryExists($outDir);
        if (! preg_match('#^'.preg_quote(self::HOST, '#').'qso/(qso_[a-z0-9]+)/index2\.html#', $launch, $g)) {
            throw new RuntimeException("Not a Quickspin launch page: {$launch}");
        }
        $game = $g[1];

        // 1. what the page loads off the static host
        $captured = $this->capture($launch);
        $rels = [];
        foreach ($captured['requests'] as $r) {
            $u = (string) ($r['url'] ?? '');
            if (str_starts_with($u, self::HOST.'qso/') && ($r['method'] ?? 'GET') === 'GET' && ! isset($r['failed']) && (int) ($r['status'] ?? 0) < 400) {
                $rels[ltrim(rawurldecode((string) parse_url(substr($u, strlen(self::HOST) - 1), PHP_URL_PATH)), '/')] = true;
            }
        }
        $rels = array_keys(array_filter($rels, fn ($v, string $k) => ! str_contains($k, '..') && ! str_ends_with($k, '/'), ARRAY_FILTER_USE_BOTH));
        if (count($rels) < 20) {
            throw new RuntimeException("{$game}: only ".count($rels).' static files loaded — '.implode('; ', array_slice($captured['errors'], 0, 2)));
        }
        $this->fetch($rels, $outDir);
        // loaded late (a feature's end, a big win), past the capture: where the host has them
        foreach (["qso/{$game}/game/assets/logo/gameLogo.png", "qso/{$game}/game/assets/general/logo.png"] as $late) {
            if (! is_file("{$outDir}/{$late}") && ($body = @file_get_contents(self::HOST.$late)) !== false && $body !== '') {
                File::ensureDirectoryExists(dirname("{$outDir}/{$late}"));
                File::put("{$outDir}/{$late}", $body);
            }
        }
        if (! is_file("{$outDir}/qso/{$game}/index2.html")) {
            throw new RuntimeException("{$game}: no index2.html");
        }
        File::put("{$outDir}/qso/{$game}/reels.js", $reels);
        foreach (self::CLIENT_FIXES as $rel => $fixes) {
            if (is_file("{$outDir}/{$rel}")) {
                File::put("{$outDir}/{$rel}", strtr((string) file_get_contents("{$outDir}/{$rel}"), $fixes));
            }
        }

        // 2. the page: its <base>, and the query string its scripts read, for play() to fill in
        $html = (string) file_get_contents("{$outDir}/qso/{$game}/index2.html");
        $page = (string) preg_replace('#<head([^>]*)>#i', '<head$1><base href="{{QS_ROOT}}qso/'.$game.'/">'
            .'<script>history.replaceState(null,"",location.pathname+"?{{QS_QUERY}}");</script>', $html, 1, $n);
        if ($n !== 1) {
            throw new RuntimeException("{$game}: no <head> in index2.html");
        }
        File::put("{$outDir}/index.html", $page);

        return ['game' => $game, 'files' => count(File::allFiles($outDir)), 'fetched' => $this->fetched, 'missing' => array_values(array_unique($this->missing))];
    }

    /** @return array{requests: list<array<string, mixed>>, errors: list<string>} */
    private function capture(string $launch): array
    {
        $out = storage_path('app/tmp/quickspin-capture-'.getmypid().'.json');
        File::ensureDirectoryExists(dirname($out));
        $result = Process::timeout(600)
            ->env(['QUICKSPIN_PLAYWRIGHT' => (string) config('services.microgaming.playwright', '/opt/pw/node_modules')])
            ->run(['node', resource_path('quickspin/capture.cjs'), $launch, $out]);
        if (! is_file($out)) {
            throw new RuntimeException('Quickspin capture failed: '.mb_strimwidth($result->errorOutput(), 0, 300));
        }
        $data = (array) json_decode((string) file_get_contents($out), true);
        File::delete([$out, str_replace('.json', '.png', $out)]);

        return ['requests' => (array) ($data['requests'] ?? []), 'errors' => (array) ($data['errors'] ?? [])];
    }

    /** @param list<string> $rels */
    private function fetch(array $rels, string $dir): void
    {
        foreach (array_chunk($rels, self::CONCURRENCY) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $rel) => $pool->as($rel)->withUserAgent('Mozilla/5.0')->timeout(120)
                    ->retry(3, 1000, fn ($e) => ! $e instanceof RequestException || $e->response->serverError(), throw: false)
                    ->get(self::HOST.implode('/', array_map('rawurlencode', explode('/', $rel)))),
                $chunk,
            ));
            foreach ($chunk as $rel) {
                $r = $responses[$rel] ?? null;
                if (! $r instanceof \Illuminate\Http\Client\Response || ! $r->successful()) {
                    $this->missing[] = $rel;

                    continue;
                }
                File::ensureDirectoryExists(dirname("{$dir}/{$rel}"));
                File::put("{$dir}/{$rel}", $r->body());
                $this->fetched++;
                if ($this->progress) {
                    ($this->progress)($rel);
                }
            }
        }
    }
}
