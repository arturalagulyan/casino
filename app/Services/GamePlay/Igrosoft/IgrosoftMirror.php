<?php

namespace App\Services\GamePlay\Igrosoft;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Mirrors an Igrosoft HTML5 client off Betboy's static host
 * (`https://static.joker-entry.link/ish/`) — the bundle ($outDir):
 *
 *   index.html                     Betboy's launch page (the client itself), its
 *                                  static host named {{IG_ROOT}} and its game
 *                                  server {{IG_SERVER}} — play() fills them in
 *   res/html5/js/createjs-….js, Loader2.js, events.js, en/<game>.js
 *   res/html5/css/styles.css       (its images are data: URIs)
 *   res/html5/images/<dir>/<atlas>.png
 *                                  every `manifest:[{src:"images/…"}]` the scripts name
 *   res/html5/sounds/<dir>/<name>.mp3
 *                                  every `path:…+"sounds/<dir>/",manifest:[{src:…}]`
 *   res/icons/<Name>.png|.ico      the page's icons
 */
class IgrosoftMirror
{
    public const string HOST = 'https://static.joker-entry.link/ish/';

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

        if (! str_contains($html, '<base href="'.self::HOST.'">') || ! preg_match('#\bgame:\s*"([a-z0-9]+)"#', $html, $g)) {
            throw new RuntimeException('Not an Igrosoft launch page: no <base> on the static host / no game code');
        }
        $game = $g[1];
        $title = preg_match('#<title>([^<]*)</title>#i', $html, $t) ? trim(html_entity_decode($t[1])) : $game;

        // 1. the code: every script / stylesheet / icon the page names (query strings dropped)
        preg_match_all('#(?:src|href)="(res/[\w./-]+)(?:\?[^"]*)?"#', $html, $m);
        $code = array_values(array_unique($m[1]));
        $this->fetch($code, $outDir, true);

        // 2. what the scripts load: image atlases and sound manifests
        $assets = [];
        foreach ($code as $rel) {
            if (str_ends_with($rel, '.js')) {
                $assets += self::assets((string) file_get_contents("{$outDir}/{$rel}"));
            }
        }
        if (! array_filter(array_keys($assets), fn (string $a) => str_contains($a, "/images/{$game}/"))) {
            throw new RuntimeException("{$game}: the client's scripts name none of its images");
        }
        $this->fetch(array_keys($assets), $outDir, false);

        // 3. the page: the hosts left for play() to fill in
        $page = str_replace('<base href="'.self::HOST.'">', '<base href="{{IG_ROOT}}">', $html);
        $page = (string) preg_replace('#server:\s*"https?://[a-z0-9.-]+/ish/spin\.php\?"#', 'server: "{{IG_SERVER}}"', $page, 1, $n);
        if ($n !== 1) {
            throw new RuntimeException("{$game}: no game server in the launch page");
        }
        if (str_contains($page, 'joker-entry.link')) {
            $left = preg_match_all('#https?://[a-z0-9.-]*joker-entry\.link[^\'"\s]*#', $page, $l) ? implode(', ', array_unique($l[0])) : '';
            throw new RuntimeException("{$game}: the launch page still names Betboy's hosts: {$left}");
        }
        File::put("{$outDir}/index.html", $page);

        return ['game' => $game, 'title' => $title, 'files' => count($code) + count($assets) + 1 - count($this->missing),
            'fetched' => $this->fetched, 'missing' => array_values(array_unique($this->missing))];
    }

    /**
     * The images and sounds a client script names, relative to the static root.
     *
     * @return array<string, true>
     */
    public static function assets(string $js): array
    {
        $out = [];
        preg_match_all('#src:"(images/[\w./-]+\.(?:png|jpe?g|webp))"#', $js, $img);
        foreach ($img[1] as $rel) {
            $out["res/html5/{$rel}"] = true;
        }
        preg_match_all('#path:[\w.]*\+\s*"/?(sounds/[\w-]+/)",manifest:\[(.*?)\]#s', $js, $snd, PREG_SET_ORDER);
        foreach ($snd as [, $dir, $list]) {
            preg_match_all('#src:"([\w.-]+\.(?:mp3|ogg|m4a))"#', $list, $s);
            foreach ($s[1] as $name) {
                $out["res/html5/{$dir}{$name}"] = true;
            }
        }

        return array_filter($out, fn ($v, string $k) => ! str_contains($k, '..'), ARRAY_FILTER_USE_BOTH);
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
                        throw new RuntimeException(self::HOST."{$rel}: ".($r instanceof \Illuminate\Http\Client\Response ? 'HTTP '.$r->status() : 'no response'));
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
