<?php

namespace App\Services\GamePlay\Kkm;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Mirrors a Mascot Gaming client off its static host
 * (`https://static.mascot.games/mascotGaming/<game>/`) — the bundle ($outDir):
 *
 *   index.html     Betboy's launch page: its <base> named {{MS_ROOT}} and its game
 *                  server {{MS_SERVER}} — play() fills them in; analytics dropped
 *   main.js, vendors.js, main.css, favicon.png, webpack chunks (`i.e(190)` → 190.js,
 *   `i.p+"…"`), and every asset they name — followed through: texture atlases
 *   (meta.image), Spine skeletons (.json → .atlas → its pages), bitmap fonts
 *   (file="…"), stylesheets (url(…))
 */
class MascotMirror extends StaticMirror
{
    public const string HOST = 'https://static.mascot.games/mascotGaming/';

    private const string EXT = 'png|jpe?g|webp|gif|svg|json|atlas|mp3|ogg|m4a|webm|mp4|woff2?|ttf|otf|fnt|xml|css|js|txt|skel|wasm';

    /**
     * @param  string  $html  the launch page (the client itself)
     * @return array{game: string, title: string, files: int, fetched: int, missing: list<string>}
     */
    public function mirror(string $html, string $outDir, ?callable $progress = null): array
    {
        $outDir = rtrim($outDir, '/');
        $this->reset($outDir, $progress);
        if (! preg_match('#<base href=["\']'.preg_quote(self::HOST, '#').'([\w-]+)/["\']\s*/?>#', $html, $b)) {
            throw new RuntimeException('Not a Mascot launch page: no <base> on the static host');
        }
        $game = $b[1];
        $base = self::HOST.$game.'/';
        $title = preg_match('#<title[^>]*>([^<]*)</title>#i', $html, $t) ? trim(html_entity_decode($t[1])) : $game;

        // 1. the code the page names
        preg_match_all('#(?:src|href)=["\'](?!https?:|//)([\w./-]+?)(?:\?[^"\']*)?["\']#', $html, $m);
        $queue = $this->fetch($base, array_values(array_unique($m[1])), $outDir, true);

        // 2. everything they name, followed through
        for ($round = 0; $queue !== [] && $round < 8; $round++) {
            $next = [];
            foreach ($queue as $rel => $body) {
                $next = [...$next, ...self::references($rel, $body)];
            }
            $queue = $this->fetch($base, array_values(array_unique($next)), $outDir, false);
        }
        if (! array_filter(array_keys($this->written), fn (string $p) => str_starts_with($p, 'assets/') && preg_match('/\.(png|jpe?g|webp)$/', $p))) {
            throw new RuntimeException("{$game}: the client names none of its images");
        }

        // 3. the page: the hosts left for play() to fill in
        $page = str_replace($b[0], '<base href="{{MS_ROOT}}">', $html);
        $page = (string) preg_replace('#window\.serverUrl\s*=\s*["\']https://[^"\']+["\']#', 'window.serverUrl="{{MS_SERVER}}"', $page, 1, $n);
        if ($n !== 1) {
            throw new RuntimeException("{$game}: no serverUrl in the launch page");
        }
        $page = (string) preg_replace('#window\.homeURL\s*=\s*\{[^}]*\}#', 'window.homeURL={"url":"javascript:history.back()","show":false,"target":"self"}', $page);
        $page = (string) preg_replace('#<script[^>]*googletagmanager[^>]*></script>|<script>[^<]*gtag\([^<]*</script>#', '', $page);
        if (preg_match('#mascot\.games|mascotrun#', $page)) {
            throw new RuntimeException("{$game}: the launch page still names Mascot's hosts");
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
        if ($ext === 'js') {
            // paths may hold spaces and brackets (Legioner "leaves right top.png", Robin of Loxley "wild (bag)/")
            preg_match_all('#"((?:assets|images|img|audio|sounds|fonts|locales?|i18n|lang)/[^"\n]+?\.(?:'.self::EXT.'))"#', $body, $a);
            preg_match_all('#\.p\+"([^"\s]+?\.(?:'.self::EXT.'))"#', $body, $p);
            preg_match_all('#\b\w\.e\((\d+)\)#', $body, $c);
            $out = [...$a[1], ...$p[1], ...array_map(fn ($id) => "{$id}.js", $c[1])];
        } elseif ($ext === 'json') {
            $j = json_decode($body, true);
            if (is_array($j)) {
                if (is_string($j['meta']['image'] ?? null)) {             // a texture atlas
                    $out[] = $dir.$j['meta']['image'];
                }
                if (isset($j['skeleton'], $j['bones'])) {               // a Spine skeleton: its atlas beside it
                    $out[] = preg_replace('/\.json$/', '.atlas', $rel);
                }
                array_walk_recursive($j, function ($v) use (&$out, $dir) {   // a manifest naming files
                    if (is_string($v) && preg_match('#^[\w./@ ()-]+\.(?:png|jpe?g|webp|mp3|ogg|m4a|json|atlas)$#', $v) && ! str_contains($v, '..')) {
                        $out[] = str_contains($v, '/') ? $v : $dir.$v;
                    }
                });
            }
        } elseif ($ext === 'atlas') {                                       // Spine atlas: its pages
            preg_match_all('#^([^\s:][^\n:]*\.(?:png|jpe?g|webp))\s*$#m', $body, $pg);
            $out = array_map(fn ($p) => $dir.trim($p), $pg[1]);
        } elseif ($ext === 'fnt' || $ext === 'xml') {                       // bitmap font pages
            preg_match_all('#file="([^"]+\.(?:png|jpe?g|webp))"#', $body, $f);
            $out = array_map(fn ($p) => $dir.$p, $f[1]);
        } elseif ($ext === 'css') {
            $out = self::cssUrls($body, $rel);
        }

        return array_values(array_unique(array_map(fn (string $p) => self::normalize($p), array_filter($out, 'is_string'))));
    }
}
