<?php

namespace App\Services\GamePlay\Aristocrat;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Mirrors an Aristocrat HTML5 client off Betboy's static host
 * (`https://static.joker-entry.link/`). Both clients load their files from code
 * (the PIXI loader's resources.js, Cocos' bundles), so the list is what the page
 * loads in headless Chromium (resources/aristocrat/capture.cjs) — they preload
 * everything, free-spin art included. The bundle keeps the host's layout:
 *
 *   index.html     the page, its static root named {{AR_ROOT}} and its game server
 *                  {{AR_SERVER}} / {{AR_WZ}} — play() fills them in
 *   ah/…           *_html: indexNew.html's _css, _js, aristocrat/_engine, aristocrat/<game>, …
 *   at/…           *_at:   at/<game>/v<n>/… (the Cocos build), at/Aristocrat/language/<game>/…
 */
class AristocratMirror
{
    public const string HOST = 'https://static.joker-entry.link/';

    private const int CONCURRENCY = 12;

    /**
     * Betboy's client bugs, fixed in the mirrored files: path (in the bundle) => [search => replace].
     * Jaguar Mist: freeSpin.data is {} until the engine's free-spin screen first opens, but the trigger
     * spin's win animation can loop over freeSpin.data.xWin before that — the round stops there.
     *
     * @var array<string, array<string, string>>
     */
    private const array CLIENT_FIXES = [
        'ah/aristocrat/jaguar_mist/js/expand.js' => ['i<freeSpin.data.xWin.length;' => 'i<(freeSpin.data.xWin||[]).length;'],
    ];

    private int $fetched = 0;

    /** @var list<string> */
    private array $missing = [];

    /** @var (callable(string): void)|null */
    private $progress;

    /**
     * @param  string  $launch  a fresh demo launch of the game (Betboy's page URL), for the capture
     * @param  string  $html    the client page (for *_html the static indexNew.html, for *_at Betboy's launch page)
     * @return array{title: string, files: int, fetched: int, missing: list<string>}
     */
    public function mirror(string $launch, string $html, bool $cocos, string $outDir, ?callable $progress = null): array
    {
        $outDir = rtrim($outDir, '/');
        $this->progress = $progress;
        $this->fetched = 0;
        $this->missing = [];
        File::deleteDirectory($outDir);
        File::ensureDirectoryExists($outDir);
        $title = preg_match('#<title>([^<]*)</title>#i', $html, $t) ? trim(html_entity_decode($t[1])) : '';

        // 1. what the page loads off the static host
        $captured = $this->capture($launch);
        $rels = [];
        foreach ($captured['requests'] as $r) {
            $u = (string) ($r['url'] ?? '');
            if (str_starts_with($u, self::HOST) && ($r['method'] ?? 'GET') === 'GET' && ! isset($r['failed']) && (int) ($r['status'] ?? 0) < 400) {
                $rel = (string) parse_url(substr($u, strlen(self::HOST) - 1), PHP_URL_PATH);
                $rels[ltrim(rawurldecode($rel), '/')] = true;
            }
        }
        $rels = array_keys(array_filter($rels, fn ($v, string $k) => $k !== '' && ! str_contains($k, '..') && ! str_ends_with($k, '/'), ARRAY_FILTER_USE_BOTH));
        if (count($rels) < 10) {
            throw new RuntimeException('Aristocrat capture: only '.count($rels).' static files loaded — '.implode('; ', array_slice($captured['errors'], 0, 2)));
        }
        $this->fetch($rels, $outDir);
        // what the stylesheets name (Cocos' splash image is a CSS background)
        $more = [];
        foreach ($rels as $rel) {
            if (str_ends_with($rel, '.css') && is_file("{$outDir}/{$rel}")) {
                preg_match_all('~url\(["\']?(?!data:|https?:|//)([^"\')?#]+)~', (string) file_get_contents("{$outDir}/{$rel}"), $u);
                foreach ($u[1] as $ref) {
                    $path = self::normalize(dirname($rel).'/'.$ref);
                    if (! in_array($path, $rels, true)) {
                        $more[$path] = true;
                    }
                }
            }
        }
        $this->fetch(array_keys($more), $outDir);
        foreach (self::CLIENT_FIXES as $rel => $fixes) {
            if (is_file("{$outDir}/{$rel}")) {
                File::put("{$outDir}/{$rel}", strtr((string) file_get_contents("{$outDir}/{$rel}"), $fixes));
            }
        }

        // 2. the page: the hosts left for play() to fill in
        if ($cocos) {
            $page = str_replace(self::HOST, '{{AR_ROOT}}', $html);
            $page = (string) preg_replace("#wz=[A-Za-z0-9+/=]+'#", "wz={{AR_WZ}}'", $page, -1, $n);
            if ($n < 1) {
                throw new RuntimeException('Aristocrat (Cocos) page: no wz= server');
            }
            // the splash art, read off the page's own origin
            $page = str_replace('const path = "\/at\/', 'const path = "{{AR_PATH}}at\/', $page);
        } else {
            // the loader reads s (base64, raw — not URL-decoded) and session off location.href
            $page = (string) preg_replace('#<head([^>]*)>#i', '<head$1><base href="{{AR_ROOT}}ah/"><script>history.replaceState(null,"",'
                .'location.pathname+(location.search||"?")+"&s="+btoa("{{AR_SERVER}}")+"&session={{AR_SESSION}}&language=en");</script>', $html, 1, $n);
            if ($n !== 1) {
                throw new RuntimeException('Aristocrat page: no <head>');
            }
        }
        if (preg_match_all('#(?:https?:)?//[a-z0-9.-]*joker-entry\.link[^\'"\s]*#', $page, $l)) {
            throw new RuntimeException('Aristocrat page still names Betboy\'s hosts: '.implode(', ', array_unique($l[0])));
        }
        File::put("{$outDir}/index.html", $page);

        return ['title' => $title, 'files' => count(File::allFiles($outDir)), 'fetched' => $this->fetched, 'missing' => array_values(array_unique($this->missing))];
    }

    private static function normalize(string $path): string
    {
        $out = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                array_pop($out);
            } elseif ($part !== '.' && $part !== '') {
                $out[] = $part;
            }
        }

        return implode('/', $out);
    }

    /** @return array{requests: list<array<string, mixed>>, errors: list<string>} */
    private function capture(string $launch): array
    {
        $out = storage_path('app/tmp/aristocrat-capture-'.getmypid().'.json');
        File::ensureDirectoryExists(dirname($out));
        $result = Process::timeout(600)
            ->env(['ARISTOCRAT_PLAYWRIGHT' => (string) config('services.microgaming.playwright', '/opt/pw/node_modules')])
            ->run(['node', resource_path('aristocrat/capture.cjs'), $launch, $out]);
        if (! is_file($out)) {
            throw new RuntimeException('Aristocrat capture failed: '.mb_strimwidth($result->errorOutput(), 0, 300));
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
