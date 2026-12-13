<?php

namespace App\Services\GamePlay\Wmg;

use App\Services\GamePlay\Kkm\StaticMirror;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Mirrors a WMG client (Phaser) off Betboy's static host
 * (`https://static.joker-entry.link/wm/<game>_wmg/`) — the bundle ($outDir):
 *
 *   index.html   Betboy's launch page: its <base> named {{WMG_ROOT}}, SESSIONBASE
 *                {{WMG_SESSIONBASE}} and REQUESTLINK {{WMG_SERVER}} — play() fills them in
 *   the scripts and stylesheets it names, and every asset they name (Phaser's
 *   load.atlas / image / audio / bitmapFont / xml paths, css url(…)) — atlases' and
 *   fonts' pages followed through
 */
class WmgMirror extends StaticMirror
{
    public const string HOST = 'https://static.joker-entry.link/wm/';

    private const string EXT = 'png|jpe?g|webp|gif|svg|json|xml|fnt|mp3|ogg|m4a|wav|woff2?|ttf|otf|css|js|ico|webmanifest|txt|mp4|webm';

    /**
     * @param  string  $html  the launch page (the client itself)
     * @return array{game: string, title: string, files: int, fetched: int, missing: list<string>}
     */
    public function mirror(string $html, string $outDir, ?callable $progress = null): array
    {
        $outDir = rtrim($outDir, '/');
        $this->reset($outDir, $progress);
        if (! preg_match('#<base href="'.preg_quote(self::HOST, '#').'(\w+)/"\s*/?>#', $html, $b)) {
            throw new RuntimeException('Not a WMG launch page: no <base> on the static host');
        }
        $game = $b[1];
        $base = self::HOST.$game.'/';
        $title = preg_match('#<title[^>]*>([^<]*)</title>#i', $html, $t) ? trim(html_entity_decode($t[1])) : $game;

        // 1. what the page names
        preg_match_all('~(?:src|href)=["\'](?!https?:|//|data:)\.?/?([^"\'?#]+?)(?:\?[^"\']*)?["\']~', $html, $m);
        $named = array_merge($m[1], self::cssUrls($html, 'index.html'));   // and its inline <style> (fonts)
        $queue = $this->fetch($base, array_values(array_unique($named)), $outDir, false);
        foreach (['js/main.js', 'js/lib.js'] as $must) {   // the code (Four Fowl Play's bundle, or the separate files)
            if (str_contains($html, $must) && ! isset($this->written[$must])) {
                throw new RuntimeException("{$game}: {$must} not on the host");
            }
        }

        // 2. everything they name, followed through
        for ($round = 0; $queue !== [] && $round < 6; $round++) {
            $next = [];
            foreach ($queue as $rel => $body) {
                $next = [...$next, ...self::references($rel, $body)];
            }
            $queue = $this->fetch($base, array_values(array_unique($next)), $outDir, false);
        }
        if (! array_filter(array_keys($this->written), fn (string $p) => str_starts_with($p, 'assets/') && preg_match('/\.(png|jpe?g)$/', $p))) {
            throw new RuntimeException("{$game}: the client names none of its images");
        }

        // 3. the page: the hosts left for play() to fill in
        $page = str_replace($b[0], '<base href="{{WMG_ROOT}}" />', $html);
        $page = (string) preg_replace('#var SESSIONBASE = "[^"]*";#', 'var SESSIONBASE = "{{WMG_SESSIONBASE}}";', $page, 1, $n1);
        $page = (string) preg_replace('#var REQUESTLINK = "[^"]*";#', 'var REQUESTLINK = "{{WMG_SERVER}}";', $page, 1, $n2);
        if ($n1 !== 1 || $n2 !== 1 || str_contains($page, 'joker-entry')) {
            throw new RuntimeException("{$game}: SESSIONBASE / REQUESTLINK not where expected in the launch page");
        }
        File::put("{$outDir}/index.html", $page);

        return ['game' => $game, 'title' => $title] + $this->summary();
    }

    /**
     * The files a mirrored file names, relative to the game folder.
     *
     * @return list<string>
     */
    public static function references(string $rel, string $body): array
    {
        $dir = str_contains($rel, '/') ? dirname($rel).'/' : '';
        $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
        $out = [];
        if ($ext === 'js' && ! str_starts_with($rel, 'node_modules/') && ! str_starts_with($rel, 'lib/')) {
            // asset paths the game names, relative to its folder
            preg_match_all('#["\']((?:assets|xml|img|images|sounds|audio|fonts|lang|locales?|data)/[^"\'\n]+?\.(?:'.self::EXT.'))["\']#', $body, $a);
            $out = $a[1];
        } elseif ($ext === 'json') {
            $j = json_decode($body, true);
            if (is_array($j) && is_string($j['meta']['image'] ?? null)) {   // a texture atlas
                $out[] = $dir.$j['meta']['image'];
            }
            if (is_array($j) && isset($j['icons']) && is_array($j['icons'])) {   // a web manifest
                foreach ($j['icons'] as $icon) {
                    if (is_string($icon['src'] ?? null) && ! preg_match('#^(https?:|//)#', $icon['src'])) {
                        $out[] = str_starts_with($icon['src'], '/') ? ltrim($icon['src'], '/') : $dir.$icon['src'];
                    }
                }
            }
        } elseif ($ext === 'xml' || $ext === 'fnt') {                         // bitmap font pages
            preg_match_all('#file="([^"]+\.(?:png|jpe?g|webp))"#', $body, $f);
            $out = array_map(fn ($p) => $dir.$p, $f[1]);
        } elseif ($ext === 'css') {
            $out = self::cssUrls($body, $rel);
        }

        return array_values(array_unique(array_map(fn (string $p) => self::normalize($p), array_filter($out, fn ($p) => is_string($p) && ! str_contains($p, '..') && ! str_contains($p, '+')))));
    }
}
