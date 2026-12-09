<?php

namespace App\Services\GamePlay\Kkm;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Mirrors a Konami HTML5 client off Betboy's static host
 * (`https://static.joker-entry.link/knm/`) — the bundle ($outDir), laid out
 * like the host's `knm/` folder:
 *
 *   index.html                    Betboy's launch page, the static root named
 *                                 {{KNM_ROOT}} — play() fills it in; its Socket.IO
 *                                 library left out (our page's shim stands in)
 *   <game>/main.min.js|css, <game>/assets/…   (the scripts' and stylesheet's files)
 *   commonStatic/connector/connector.js|css (+ its pictures)
 */
class KonamiMirror extends StaticMirror
{
    public const string HOST = 'https://static.joker-entry.link/knm/';

    /**
     * @param  string  $html  Betboy's launch page
     * @return array{game: string, title: string, files: int, fetched: int, missing: list<string>}
     */
    public function mirror(string $html, string $outDir, ?callable $progress = null): array
    {
        $outDir = rtrim($outDir, '/');
        $this->reset($outDir, $progress);
        if (! preg_match('#data-game="(\w+)"#', $html, $g) || ! str_contains($html, self::HOST.$g[1].'/')) {
            throw new RuntimeException('Not a Konami launch page: no data-game on the static host');
        }
        $game = $g[1];
        $title = preg_match('#<title[^>]*>([^<]*)</title>#i', $html, $t) ? trim(html_entity_decode($t[1])) : $game;

        // 1. the code the page names (Socket.IO left out)
        preg_match_all('#(?:src|href)="'.preg_quote(self::HOST, '#').'([\w./-]+?)(?:\?[^"]*)?"#', $html, $m);
        $code = array_values(array_filter(array_unique(array_map(fn (string $p) => self::normalize($p), $m[1])), fn (string $p) => ! str_ends_with($p, 'socket.io.js')));
        $bodies = $this->fetch(self::HOST, $code, $outDir, true);

        // 2. what they load: webpack assets (relative to the game folder), stylesheet pictures
        foreach ($bodies as $rel => $body) {
            $dir = dirname($rel);
            if (str_ends_with($rel, '.js')) {
                preg_match_all('#"((?:assets|images|img|sounds|fonts)/[^"\s]+\.\w{2,5})"#', $body, $a);
                $this->fetch(self::HOST, array_map(fn (string $p) => self::normalize("{$dir}/{$p}"), array_unique($a[1])), $outDir, false);
            } elseif (str_ends_with($rel, '.css')) {
                $css = $this->fetch(self::HOST, self::cssUrls($body, $rel), $outDir, false);
                foreach ($css as $r => $b) {   // stylesheets the stylesheet imports
                    if (str_ends_with($r, '.css')) {
                        $this->fetch(self::HOST, self::cssUrls($b, $r), $outDir, false);
                    }
                }
            }
        }
        if (! array_filter(array_keys($this->written), fn (string $p) => str_starts_with($p, "{$game}/assets/") && preg_match('/\.(png|jpe?g|webp)$/', $p))) {
            throw new RuntimeException("{$game}: the client names none of its images");
        }

        // 3. the page: the static root left for play() to fill in, no Socket.IO
        $page = (string) preg_replace('#<script[^>]+socket\.io\.js[^>]*></script>\s*#', '', $html);
        $page = str_replace(self::HOST, '{{KNM_ROOT}}', $page);
        $page = (string) preg_replace('#(\{\{KNM_ROOT\}\}[\w/.-]+?)/+(main\.min\.\w+)#', '$1/$2', $page);
        if (str_contains($page, 'joker-entry.link')) {
            throw new RuntimeException("{$game}: the launch page still names Betboy's hosts");
        }
        File::put("{$outDir}/index.html", $page);

        return ['game' => $game, 'title' => $title] + $this->summary();
    }
}
