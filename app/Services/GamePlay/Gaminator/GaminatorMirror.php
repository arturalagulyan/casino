<?php

namespace App\Services\GamePlay\Gaminator;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Mirrors a Gaminator HTML5 client off Betboy's static host
 * (`https://static.joker-entry.link/nmh/`) — the bundle ($outDir) keeps the
 * host's layout, so the page's `../lib/` still resolves:
 *
 *   index.html               Betboy's launch page (the client itself), its <base>
 *                            named {{GM_ROOT}}<game>/ and its game server
 *                            {{GM_SERVER}} — play() fills them in
 *   lib/*.js, lib/*.css      the shared engine (Phaser, bluebird, …)
 *   <game>/dist/bundle.js, dist/font.css (+ the fonts it names)
 *   <game>/assets/…          every "assets/…" the bundle names (images, atlases, sounds)
 *   images/…                 anything else the page names above its game (../)
 */
class GaminatorMirror
{
    public const string HOST = 'https://static.joker-entry.link/nmh/';

    private const int CONCURRENCY = 12;

    private int $fetched = 0;

    /** @var list<string> */
    private array $missing = [];

    /** @var (callable(string): void)|null */
    private $progress;

    /**
     * @param  string  $html  Betboy's launch page
     * @return array{game: string, title: string, files: int, fetched: int, missing: list<string>}
     */
    public function mirror(string $html, string $outDir, ?callable $progress = null): array
    {
        $outDir = rtrim($outDir, '/');
        $this->progress = $progress;
        $this->fetched = 0;
        $this->missing = [];
        File::deleteDirectory($outDir);
        File::ensureDirectoryExists($outDir);

        if (! preg_match('#<base href="(?:https:)?//static\.joker-entry\.link/nmh/([a-z0-9_]+)/">#', $html, $g)) {
            throw new RuntimeException('Not a Gaminator launch page: no <base> on the static host');
        }
        $game = $g[1];
        $title = preg_match('#<title>([^<]*)</title>#i', $html, $t) ? trim(html_entity_decode($t[1])) : $game;

        // 1. the code: every script / stylesheet the page names, relative to its <base>
        preg_match_all('#(?:src|href)="((?:\.\./)?[\w./-]+\.(?:js|css))"#', $html, $m);
        preg_match_all('#url\(((?:\.\./)[\w./-]+)\)#', $html, $u);
        $code = array_values(array_unique(array_map(fn (string $r) => self::rel($game, $r), $m[1])));
        $this->fetch($code, $outDir, true);
        $this->fetch(array_values(array_unique(array_map(fn (string $r) => self::rel($game, $r), $u[1]))), $outDir, false);

        // 2. what the bundle loads, and the fonts its stylesheet names
        $bundle = "{$outDir}/{$game}/dist/bundle.js";
        if (! is_file($bundle)) {
            throw new RuntimeException("{$game}: no dist/bundle.js");
        }
        preg_match_all('#"(assets/[\w./-]+\.(?:png|jpe?g|webp|json|mp3|ogg|m4a|xml|fnt|atlas))"#', (string) file_get_contents($bundle), $a);
        $assets = array_values(array_unique(array_map(fn (string $r) => "{$game}/{$r}", $a[1])));
        if (! array_filter($assets, fn (string $r) => str_ends_with($r, '.png'))) {
            throw new RuntimeException("{$game}: the bundle names none of its images");
        }
        foreach ($code as $rel) {
            if (str_ends_with($rel, '.css') && is_file("{$outDir}/{$rel}")) {
                preg_match_all('#url\(["\']?([\w./-]+\.(?:woff2?|ttf|otf|eot|svg|png))["\']?\)#', (string) file_get_contents("{$outDir}/{$rel}"), $f);
                foreach ($f[1] as $font) {
                    $assets[] = self::normalize(dirname($rel).'/'.$font);
                }
            }
        }
        $this->fetch(array_values(array_unique($assets)), $outDir, false);

        // 3. the page: the hosts left for play() to fill in
        $page = (string) preg_replace('#<base href="(?:https:)?//static\.joker-entry\.link/nmh/'.$game.'/">#', '<base href="{{GM_ROOT}}'.$game.'/">', $html);
        $page = (string) preg_replace('#window\.serverUrl="https://[a-z0-9.-]+/nmh/spin\.php"#', 'window.serverUrl="{{GM_SERVER}}"', $page, 1, $n);
        if ($n !== 1) {
            throw new RuntimeException("{$game}: no game server in the launch page");
        }
        if (str_contains($page, 'joker-entry.link')) {
            $left = preg_match_all('#(?:https?:)?//[a-z0-9.-]*joker-entry\.link[^\'"\s]*#', $page, $l) ? implode(', ', array_unique($l[0])) : '';
            throw new RuntimeException("{$game}: the launch page still names Betboy's hosts: {$left}");
        }
        File::put("{$outDir}/index.html", $page);

        $files = count(File::allFiles($outDir));

        return ['game' => $game, 'title' => $title, 'files' => $files, 'fetched' => $this->fetched, 'missing' => array_values(array_unique($this->missing))];
    }

    /** A path the page names (relative to its <base>, nmh/<game>/) as a path under the static root. */
    private static function rel(string $game, string $ref): string
    {
        return self::normalize("{$game}/{$ref}");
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

    /**
     * Download `$rels` (relative to the static root) into `$dir`; a miss is fatal when `$required`.
     *
     * @param  list<string>  $rels
     */
    private function fetch(array $rels, string $dir, bool $required): void
    {
        foreach (array_chunk($rels, self::CONCURRENCY) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $rel) => $pool->as($rel)->withUserAgent('Mozilla/5.0')->timeout(120)
                    ->retry(3, 1000, fn ($e) => ! $e instanceof RequestException || $e->response->serverError(), throw: false)
                    ->get(self::HOST.$rel),
                $chunk,
            ));
            foreach ($chunk as $rel) {
                $r = $responses[$rel] ?? null;
                if (! $r instanceof \Illuminate\Http\Client\Response || ! $r->successful()) {
                    if ($required) {
                        throw new RuntimeException("{$rel}: not on the static host (".($r instanceof \Illuminate\Http\Client\Response ? $r->status() : 'no response').')');
                    }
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
