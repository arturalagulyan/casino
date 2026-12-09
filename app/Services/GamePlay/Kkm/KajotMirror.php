<?php

namespace App\Services\GamePlay\Kkm;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Mirrors a Kajot HTML5 client off Betboy's static host
 * (`https://static.joker-entry.link/kjt/<game>/`) — the bundle ($outDir):
 *
 *   index.html               Betboy's launch page: its <base> named {{KJT_ROOT}} and
 *                            GAMEURL {{KJT_SERVER}} (where the client loads
 *                            config/config.php from) — play() fills them in
 *   index.js, styles.css, gameconf.js, favicon.ico, framework/…
 *   assets/…                 every file the client's asset table names (images at
 *                            quality 100 — `{q}`; `{l}` = en), fonts from the CSS
 *   config/translations.js   the shared translations (static host kjt/config/)
 */
class KajotMirror extends StaticMirror
{
    public const string HOST = 'https://static.joker-entry.link/kjt/';

    /**
     * @param  string  $html  Betboy's launch page
     * @param  list<string>  $symbols  the symbol names the setup lists (logic.symbols[].name): the client loads
     *                                 assets/img/symbols/<name>/<name>_sprite_{q}.png (and _blur_) for each
     * @return array{game: string, title: string, files: int, fetched: int, missing: list<string>}
     */
    public function mirror(string $html, string $outDir, ?callable $progress = null, array $symbols = []): array
    {
        $outDir = rtrim($outDir, '/');
        $this->reset($outDir, $progress);
        if (! preg_match('#<base href="'.preg_quote(self::HOST, '#').'(\w+)/+"\s*/?>#', $html, $b)) {
            throw new RuntimeException('Not a Kajot launch page: no <base> on the static host');
        }
        $game = $b[1];
        $base = self::HOST.$game.'/';
        $title = preg_match('#<title[^>]*>([^<]*)</title>#i', $html, $t) ? trim(html_entity_decode($t[1])) : $game;

        // 1. the code the page names, and what the client always loads
        preg_match_all('#(?:src|href)="(?!https?:|//)([\w./-]+)(?:\?[^"]*)?"#', $html, $m);
        $named = array_values(array_unique([...$m[1], 'index.js', 'gameconf.js']));
        $icons = array_values(array_filter($named, fn (string $p) => (bool) preg_match('/\.(ico|png|svg)$/', $p)));
        $code = $this->fetch($base, array_values(array_diff($named, $icons)), $outDir, true);
        $this->fetch($base, [...$icons, 'favicon.ico'], $outDir, false);   // not every game has its icon on the host
        $this->fetch(self::HOST.'config/', ['translations.js'], $outDir, true, 'config/');

        // 2. what the scripts load: their asset tables and framework files; the stylesheet's fonts
        $assets = [];
        foreach ($code as $rel => $body) {
            if (str_ends_with($rel, '.js')) {
                $assets = [...$assets, ...self::assets($body)];
            } elseif (str_ends_with($rel, '.css')) {
                $assets = [...$assets, ...self::cssUrls($body, $rel)];
            }
        }
        if (! array_filter($assets, fn (string $a) => str_starts_with($a, 'assets/img/'))) {
            throw new RuntimeException("{$game}: the client's scripts name none of its images");
        }
        $suffixes = ['_sprite_{q}.png', '_blur_{q}.png'];
        foreach ($code as $rel => $body) {
            if (str_ends_with($rel, '.js')) {
                $suffixes = [...$suffixes, ...self::symbolFiles($body)];
            }
        }
        foreach ($symbols as $name) {
            if (preg_match('/^[\w-]+$/', $name)) {
                foreach (array_unique($suffixes) as $suffix) {
                    $assets[] = "assets/img/symbols/{$name}/{$name}".str_replace('{q}', '100', $suffix);
                }
            }
        }
        $fetched = $this->fetch($base, $assets, $outDir, false);
        // the info pages (help) may name pictures of their own
        foreach ($fetched as $rel => $body) {
            if (str_starts_with($rel, 'assets/info/') && str_ends_with($rel, '.json')) {
                preg_match_all('#"((?:assets/)?img/[^"]+\.(?:png|jpe?g|webp|svg))"#', $body, $i);
                $this->fetch($base, array_map(fn (string $p) => str_starts_with($p, 'assets/') ? $p : 'assets/'.$p, $i[1]), $outDir, false);
            } elseif (str_ends_with($rel, '.css')) {
                $this->fetch($base, self::cssUrls($body, $rel), $outDir, false);
            }
        }

        // 3. the page: the hosts left for play() to fill in
        $page = (string) preg_replace('#<base href="'.preg_quote(self::HOST, '#').'\w+/+"\s*/?>#', '<base href="{{KJT_ROOT}}"/>', $html, 1);
        $page = (string) preg_replace('#var GAMEURL = "https://[^"]+";#', 'var GAMEURL = "{{KJT_SERVER}}";', $page, 1, $n);
        if ($n !== 1) {
            throw new RuntimeException("{$game}: no GAMEURL in the launch page");
        }
        $page = (string) preg_replace('#(\.js)\?v=[\w.-]+#', '$1', $page);
        if (str_contains($page, 'joker-entry.link')) {
            throw new RuntimeException("{$game}: the launch page still names Betboy's hosts");
        }
        File::put("{$outDir}/index.html", $page);

        return ['game' => $game, 'title' => $title] + $this->summary();
    }

    /**
     * The per-symbol files a client script builds from the symbol's name —
     * `r+"symbols/"+e+"/"+e+"_blend_{q}.png"`, numbered ones
     * (`e+"_anim_"+n+"_atlas_{q}.json"`, n 0–3) — as suffixes to `<name>`.
     *
     * @return list<string>
     */
    public static function symbolFiles(string $js): array
    {
        $out = [];
        preg_match_all('#\+"/"\+(\w)\+"(_[\w]*\{q\}\.\w{2,5})"#', $js, $m);
        $out = $m[2];
        preg_match_all('#\+"/"\+(\w)\+"(_[\w]*)"\+\w\+"(_[\w]*\{q\}\.\w{2,5})"#', $js, $n, PREG_SET_ORDER);
        foreach ($n as [, , $pre, $post]) {
            for ($i = 0; $i <= 3; $i++) {
                $out[] = $pre.$i.$post;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * The files a Kajot client script names, relative to its static root: its
     * asset table (`<img>+"reels/…_{q}.png"`, `<audio>+"….ogg"`) and the
     * literal `assets/…` / `framework/…` paths — `{q}` = 100, `{l}` = en.
     *
     * @return list<string>
     */
    public static function assets(string $js): array
    {
        $out = [];
        preg_match_all('#\b([A-Za-z_$][\w$]*)="(assets/[\w/-]*/)"#', $js, $v, PREG_SET_ORDER);
        foreach ($v as [, $var, $dir]) {
            preg_match_all('#(?<![\w$.])'.preg_quote($var, '#').'\+"([^"]+\.\w{2,5})"#', $js, $f);
            foreach ($f[1] as $rel) {
                $out[] = $dir.$rel;
            }
            // numbered in a loop: `for(var t=1;t<=5;t++)a["x_"+t]=o+"x_"+t+".ogg"`
            preg_match_all('#for\(var (\w)=(\d+);\1<(=?)(\d+);\1\+\+\)[^;]{0,120}?(?<![\w$.])'.preg_quote($var, '#').'\+"([^"]+)"\+\1\+"([^"]*\.\w{2,5})"#', $js, $loops, PREG_SET_ORDER);
            foreach ($loops as [, , $from, $eq, $to, $pre, $post]) {
                for ($i = (int) $from; $i < (int) $to + ($eq === '=' ? 1 : 0) && $i < 100; $i++) {
                    $out[] = $dir.$pre.$i.$post;
                }
            }
        }
        preg_match_all('#"((?:assets|framework)/[^"\s]+\.(?:png|jpe?g|webp|json|ogg|mp3|m4a|ttf|otf|woff2?|js|css|atlas|fnt|xml|txt))"#', $js, $l);
        $out = [...$out, ...$l[1]];
        $out = array_map(fn (string $p) => str_replace(['{q}', '{l}'], ['100', 'en'], $p), $out);

        return array_values(array_unique(array_filter($out, fn (string $p) => ! str_contains($p, '{') && ! str_contains($p, '..'))));
    }
}
