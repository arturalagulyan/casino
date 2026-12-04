<?php

namespace App\Services\GamePlay\Nextgen;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Mirrors an Aristocrat game on NextGen's client off Betboy's static host
 * (`https://static.joker-entry.link/ah/`): wrapper.html, wrapper_common/…, and
 * the game's folder. It loads them from code, so the list is what the page loads
 * in headless Chromium (resources/nextgen/capture.cjs). The bundle keeps the
 * host's layout:
 *
 *   index.html     wrapper.html, its <base> named {{NG_ROOT}}ah/ and its query string
 *                  (nyxroot = the game server, ours) {{NG_QUERY}} — play() fills them in
 *   ah/…           wrapper.html, wrapper_common/, scratchids.js, <game>/…
 */
class NextgenMirror
{
    public const string HOST = 'https://static.joker-entry.link/';

    private const int CONCURRENCY = 12;

    private int $fetched = 0;

    /** @var list<string> */
    private array $missing = [];

    /** @var (callable(string): void)|null */
    private $progress;

    /**
     * @param  string  $launch  a fresh demo launch of the game (Betboy's page URL), for the capture
     * @return array{game: string, files: int, fetched: int, missing: list<string>}
     */
    public function mirror(string $launch, string $outDir, ?callable $progress = null): array
    {
        $outDir = rtrim($outDir, '/');
        $this->progress = $progress;
        $this->fetched = 0;
        $this->missing = [];
        File::deleteDirectory($outDir);
        File::ensureDirectoryExists($outDir);
        if (! preg_match('#^'.preg_quote(self::HOST, '#').'ah/wrapper\.html\?#', $launch)) {
            throw new RuntimeException("Not a NextGen launch page: {$launch}");
        }
        parse_str((string) parse_url($launch, PHP_URL_QUERY), $q);
        $game = (string) ($q['gamename'] ?? '');

        // 1. what the page loads off the static host
        $captured = $this->capture($launch);
        $rels = [];
        foreach ($captured['requests'] as $r) {
            $u = (string) ($r['url'] ?? '');
            if (str_starts_with($u, self::HOST.'ah/') && ($r['method'] ?? 'GET') === 'GET' && ! isset($r['failed']) && (int) ($r['status'] ?? 0) < 400) {
                $rels[ltrim(rawurldecode((string) parse_url(substr($u, strlen(self::HOST) - 1), PHP_URL_PATH)), '/')] = true;
            }
        }
        $rels = array_keys(array_filter($rels, fn ($v, string $k) => ! str_contains($k, '..') && ! str_ends_with($k, '/'), ARRAY_FILTER_USE_BOTH));
        if (count($rels) < 20) {
            throw new RuntimeException("{$game}: only ".count($rels).' static files loaded — '.implode('; ', array_slice($captured['errors'], 0, 2)));
        }
        $this->fetch($rels, $outDir);
        if (! is_file("{$outDir}/ah/wrapper.html")) {
            throw new RuntimeException("{$game}: no wrapper.html");
        }

        // the sounds and pictures its scripts name (sounds load only with sound on — the capture
        // says no to it; the free games' background (pattern_free.jpg) only in free games)
        $sounds = [];
        foreach (File::glob("{$outDir}/ah/{$game}/*.js") as $js) {
            preg_match_all('#["\']([\w-]+\.(?:mp3|ogg|m4a|jpg|png))["\']#', (string) file_get_contents($js), $a);
            foreach ($a[1] as $f) {
                $sounds["ah/{$game}/{$f}"] = true;
            }
        }
        $this->fetch(array_values(array_diff(array_keys($sounds), $rels)), $outDir);

        // its static config (POSTed for on Betboy's host, so not in the capture)
        File::ensureDirectoryExists("{$outDir}/ah/amazonaws");
        File::put("{$outDir}/ah/amazonaws/get.json", '{"freeplay":true,"behaviour":true,"timing":true,"tracking":true,"trackinginterval":1}');

        // 2. the page: its <base>, and the query string its scripts read, for play() to fill in
        $html = (string) file_get_contents("{$outDir}/ah/wrapper.html");
        $page = (string) preg_replace('#<head([^>]*)>#i', '<head$1><base href="{{NG_ROOT}}ah/">'
            .'<script>history.replaceState(null,"",location.pathname+"?{{NG_QUERY}}");'
            // its static config (amazonaws/get.json) is POSTed for; a static file is served to a GET
            .'(function(o){XMLHttpRequest.prototype.open=function(m,u){if(/amazonaws\/get\.json/.test(u))m="GET";'
            .'return o.apply(this,[m].concat([].slice.call(arguments,1)));};})(XMLHttpRequest.prototype.open);</script>', $html, 1, $n);
        if ($n !== 1) {
            throw new RuntimeException("{$game}: no <head> in wrapper.html");
        }
        File::put("{$outDir}/index.html", $page);

        return ['game' => $game, 'files' => count(File::allFiles($outDir)), 'fetched' => $this->fetched, 'missing' => array_values(array_unique($this->missing))];
    }

    /** @return array{requests: list<array<string, mixed>>, errors: list<string>} */
    private function capture(string $launch): array
    {
        $out = storage_path('app/tmp/nextgen-capture-'.getmypid().'.json');
        File::ensureDirectoryExists(dirname($out));
        $result = Process::timeout(600)
            ->env(['NEXTGEN_PLAYWRIGHT' => (string) config('services.microgaming.playwright', '/opt/pw/node_modules')])
            ->run(['node', resource_path('nextgen/capture.cjs'), $launch, $out]);
        if (! is_file($out)) {
            throw new RuntimeException('NextGen capture failed: '.mb_strimwidth($result->errorOutput(), 0, 300));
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
