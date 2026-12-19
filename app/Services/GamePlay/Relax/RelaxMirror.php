<?php

namespace App\Services\GamePlay\Relax;

use App\Services\GamePlay\Kkm\StaticMirror;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Mirrors a Relax Gaming client off Betboy's static host
 * (`https://static.joker-entry.link/rg/<game>/`) — the bundle ($outDir):
 *
 *   index.html     our page: Betboy's launch page (or, for older builds, its
 *                  commonStatic/frame.html) with the client's root as <base>
 *                  ({{RG_ROOT}}), its config (window.config, rg/config.php)
 *                  inlined as {{RG_CONFIG}}, its client config URL {{RG_CLIENTCONFIG}} (the
 *                  client reads it from the query's `configurl`)
 *                  and its launch query set without a reload
 *   bundle.js (static/bundle.js), style/…, every asset the bundle names: its
 *   `src:"…"` entries through the prefixes / suffixes it puts around them
 *   ("assets/desktop/"+e.src+"@2x.json"), its quoted paths, its hashed files,
 *   then what those name — a texture atlas's pages (meta.image, spine .atlas),
 *   a sound sprite's urls, a bitmap font's pages, a stylesheet's url()s
 *   relax-translation.json   rg/translation.php, as served
 *   commonStatic/…           the Relax logo the preloader shows
 *
 * A file a check finds missing goes in `$extra` (bonus_config relax.extra_files).
 */
class RelaxMirror extends StaticMirror
{
    public const string STATIC = 'https://static.joker-entry.link/';

    private const string EXT = 'png|jpe?g|webp|gif|svg|json|atlas|xml|fnt|txt|ttf|otf|woff2?|mp3|ogg|m4a|ac3|webm|mp4|css|js|skel|basis|ktx2|gltf|glb|bin';

    /**
     * The client's root and the files its page loads.
     *
     * @return array{root: string, game: string, bundle: string}
     */
    public static function root(string $page): array
    {
        if (! preg_match('#<base\s+href=["\'](?:https://static\.joker-entry\.link)?/rg/([\w-]+)/[^"\']*["\']#i', $page, $b)) {
            throw new RuntimeException('Not a Relax launch page: no <base> under /rg/');
        }
        $game = $b[1];
        $bundle = preg_match('#[\'"](static/bundle\.js)[\'"]#', $page) ? 'static/bundle.js' : 'bundle.js';

        return ['root' => self::STATIC."rg/{$game}/", 'game' => $game, 'bundle' => $bundle];
    }

    /** @return list<string> */
    public static function bundleUrls(string $page): array
    {
        $r = self::root($page);

        return [$r['root'].$r['bundle']];
    }

    /**
     * @param  string  $page  Betboy's launch page (the client itself, or frame.html)
     * @param  array{config_js: string, client_config: string, translation: string, game_id: string, host: string, extra_files?: list<string>}  $setup
     *                                                                                                                                                  rg/config.php, getclientconfig, translation.php as Betboy's session `host` serves them
     * @return array{game: string, title: string, files: int, fetched: int, missing: list<string>}
     */
    public function mirror(string $page, array $setup, string $outDir, ?callable $progress = null): array
    {
        $outDir = rtrim($outDir, '/');
        $this->reset($outDir, $progress);
        $this->expected = [];
        ['root' => $root, 'game' => $game, 'bundle' => $bundleRel] = self::root($page);
        $title = preg_match('#<title[^>]*>([^<]*)</title>#i', $page, $t) ? trim(html_entity_decode($t[1])) : $game;

        // 1. the page's own files
        preg_match_all('#(?:src|href)=["\'](?!https?:|//|data:|javascript:)([\w./-]+?\.(?:css|js|png|jpe?g))(?:\?[^"\']*)?["\']#', $page, $m);
        $code = $this->fetch($root, array_values(array_unique([$bundleRel, ...$m[1]])), $outDir, false);
        $js = $code[$bundleRel] ?? throw new RuntimeException("{$game}: {$bundleRel} not on the host");
        $this->fetch(self::STATIC.'rg/', ['commonStatic/relax_logo.png'], $outDir, false);
        $dir = dirname($bundleRel) === '.' ? '' : dirname($bundleRel).'/';

        // 2. what the bundle names
        $files = [];
        foreach ($code as $rel => $body) {
            if (str_ends_with($rel, '.css')) {
                $files = [...$files, ...self::cssUrls($body, $rel)];
            }
        }
        $files = [...$files, ...self::named($js, $dir), ...array_map(fn ($p) => self::normalize($p), (array) ($setup['extra_files'] ?? []))];
        $more = $this->fetch($root, array_values(array_unique($files)), $outDir, false);

        // 3. what those name, two levels down (atlas → its pages)
        for ($depth = 0; $depth < 3 && $more !== []; $depth++) {
            $next = [];
            foreach ($more as $rel => $body) {
                $next = [...$next, ...self::refs($rel, $body)];
            }
            $more = $this->fetch($root, array_values(array_unique($next)), $outDir, false);
        }
        // a candidate that is not on the host is no file of the client's
        $this->missing = array_values(array_intersect($this->missing, $this->expected));

        // 4. the config scripts (hosts left for play() / RelaxController), translations, the page
        $host = preg_quote(rtrim($setup['host'], '/'), '#');
        $common = [];
        foreach (['config_js' => 'relax-config.js', 'client_config' => 'relax-clientconfig.json'] as $k => $file) {
            $body = (string) preg_replace('#'.$host.'/skvCore/WebEngine\.php\?#', '{{RG_SERVER}}', $setup[$k]);
            $body = (string) preg_replace('#'.$host.'/rg/translation\.php#', '{{RG_ROOT}}relax-translation.json', $body);
            preg_match_all('#https://static\.joker-entry\.link/rg/commonStatic/+([\w./-]+)#', $body, $c);
            $common = [...$common, ...$c[1]];
            $body = (string) preg_replace('#https://static\.joker-entry\.link/rg/commonStatic/+#', '{{RG_ROOT}}commonStatic/', $body);
            if (preg_match('#joker-entry|betboy#i', $body, $left)) {
                throw new RuntimeException("{$game}: {$file} still names Betboy's hosts ({$left[0]})");
            }
            File::put("{$outDir}/{$file}", $body);
        }
        $this->fetch(self::STATIC.'rg/commonStatic/', array_values(array_unique($common)), $outDir, false, 'commonStatic/');
        File::put("{$outDir}/relax-translation.json", $setup['translation']);
        File::put("{$outDir}/index.html", self::page($page, $setup['game_id'], $bundleRel));

        return ['game' => $game, 'title' => $title] + $this->summary();
    }

    /** @var list<string> files the client surely loads (a miss among them is reported) */
    private array $expected = [];

    /**
     * Asset paths the bundle names: quoted relative paths with a file extension,
     * hashed files (webpack's file-loader), and each `src:"…"` entry through
     * every prefix / suffix the bundle puts around an entry's src.
     *
     * @return list<string>
     */
    private function named(string $js, string $dir): array
    {
        $ext = self::EXT;
        $out = [];
        preg_match_all('#["\'](?:\./)?((?:[\w@ -]+/)*[\w@ .-]+\.(?:'.$ext.'))["\']#i', $js, $m);
        foreach ($m[1] as $p) {
            if (! preg_match('#^(?:[\w-]+\.(?:js|json|css)|\w+\.(?:png|jpg))$#', $p) || preg_match('#^[a-f0-9]{20,}\.#', $p)) {
                $out[] = $p;   // (bare names like "index.js", "x.png" are code, not files)
            }
        }
        $this->expected = [...$this->expected, ...$out];
        // a device suffix put in before the extension (Dead Riders Trail: "assets/bonus.json"
        // → assets/bonus@desktop_compressed.json, …@mobile.json; spines: …_compressed.json)
        if (str_contains($js, '"@desktop') || str_contains($js, '"_compressed"')) {
            foreach ($out as $p) {
                if (preg_match('#^(.+)\.(json|png|jpe?g|webp|atlas|ogg|m4a|mp3)$#', $p, $x) && ! str_contains($x[1], '@')) {
                    foreach (['@desktop', '@desktop_compressed', '@mobile', '@mobile_compressed', '_compressed'] as $suffix) {
                        $out[] = "{$x[1]}{$suffix}.{$x[2]}";
                    }
                }
            }
        }
        preg_match_all('#\b[a-f0-9]{32}\.(?:'.$ext.')\b#', $js, $h);
        foreach ($h[0] as $f) {
            $out[] = $dir.$f;
            $this->expected[] = $dir.$f;
        }
        // src entries and how they are turned into paths
        preg_match_all('#\bsrc:"([^"]+)"#', $js, $s);
        $srcs = array_values(array_unique($s[1]));
        $wraps = [['', ''], ['', '.json'], ['', '@2x.json']];
        preg_match_all('#"([\w./-]*)"\+\w+\.src\+"([\w@./-]*)"#', $js, $w, PREG_SET_ORDER);
        foreach ($w as $x) {
            $wraps[] = [$x[1], $x[2]];
        }
        preg_match_all('#(?<!")\b\w+\.src\+"([\w@./-]+)"#', $js, $w);
        foreach ($w[1] as $suffix) {
            $wraps[] = ['', $suffix];
        }
        preg_match_all('#"([\w./-]+/)"\+\w+\.src\b(?!\+")#', $js, $w);
        foreach ($w[1] as $prefix) {
            $wraps[] = [$prefix, ''];
            $wraps[] = [$prefix, '.json'];
        }
        $wraps = array_values(array_unique(array_map(fn ($x) => $x[0]."\0".$x[1], $wraps)));
        foreach ($srcs as $src) {
            if (preg_match('#^(https?:|//|data:)#', $src) || str_contains($src, '..')) {
                continue;
            }
            if (preg_match('#\.(?:'.$ext.')$#i', $src)) {
                $out[] = ltrim($src, './');
                $this->expected[] = ltrim($src, './');

                continue;
            }
            foreach ($wraps as $wrap) {
                [$pre, $suf] = explode("\0", $wrap);
                if ($suf !== '' || $pre !== '') {
                    $out[] = self::normalize($pre.$src.$suf);
                }
            }
        }

        // per-device folders, "@2x" put in before the extension on desktop (Money Train 3:
        // "spines/low_symbols/L5.json" → assets/desktop/spines/low_symbols/L5@2x.json,
        // assets/mobile/spines/low_symbols/L5.json), extensionless names too
        if (preg_match('#\["desktop","@2x"\]|"desktop"\)?\+"/"\+\(?[^;]{0,80}replace\("\.","@2x\."\)#', $js)) {
            $tops = [];
            $rel = array_filter([...$srcs, ...$out], fn ($p) => ! str_starts_with($p, 'assets/') && ! preg_match('#^(https?:|//|data:)#', $p));
            foreach ($rel as $p) {
                if (str_contains($p, '/')) {
                    $tops[explode('/', $p)[0]] = true;
                }
            }
            preg_match_all('#"([\w-]+/[\w/-]+)"#', $js, $bare);
            foreach ($bare[1] as $b) {
                if (isset($tops[explode('/', $b)[0]])) {
                    $rel = [...$rel, "{$b}.png", "{$b}.jpg", "{$b}.json"];
                }
            }
            foreach (array_unique($rel) as $p) {
                if (preg_match('#^(.+)\.(\w+)$#', ltrim($p, './'), $x)) {
                    $out[] = "assets/desktop/{$x[1]}@2x.{$x[2]}";
                    $out[] = "assets/mobile/{$x[1]}.{$x[2]}";
                }
            }
        }

        return array_values(array_unique(array_filter($out, fn ($p) => $p !== '' && ! str_contains($p, '//'))));
    }

    /**
     * Files a mirrored file names, relative to the client root.
     *
     * @return list<string>
     */
    public static function refs(string $rel, string $body): array
    {
        $dir = str_contains($rel, '/') ? dirname($rel).'/' : '';
        $out = [];
        if (str_ends_with($rel, '.gltf')) {   // a 3D model: its buffers and textures beside it
            $j = json_decode($body, true);
            foreach ([...(array) ($j['buffers'] ?? []), ...(array) ($j['images'] ?? [])] as $b) {
                $u = is_array($b) ? ($b['uri'] ?? null) : null;
                if (is_string($u) && ! str_starts_with($u, 'data:')) {
                    $out[] = $dir.$u;
                }
            }

            return $out;
        }
        if (str_ends_with($rel, '.json')) {
            $j = json_decode($body, true);
            if (! is_array($j)) {
                return [];
            }
            foreach (['image', 'normal_map'] as $k) {
                if (is_string($j['meta'][$k] ?? null)) {
                    $out[] = $dir.$j['meta'][$k];
                }
            }
            foreach ((array) ($j['meta']['related_multi_packs'] ?? []) as $p) {
                $out[] = $dir.$p;
            }
            foreach ((array) ($j['urls'] ?? $j['src'] ?? []) as $u) {   // sound sprite: urls relative to the client root
                if (is_string($u)) {
                    $out[] = ltrim($u, './');
                }
            }
            if (isset($j['skeleton'], $j['bones'])) {   // spine: its atlas beside it
                $out[] = (string) preg_replace('#\.json$#', '.atlas', $rel);
                if (preg_match('#^(.*)@2x\.json$#', $rel, $x)) {
                    $out[] = $x[1].'.atlas';
                }
            }
            if (isset($j['emitters']) || isset($j['textures'])) {
                foreach ((array) ($j['textures'] ?? []) as $t) {
                    if (is_string($t)) {
                        $out[] = $dir.$t;
                    }
                }
            }
        } elseif (str_ends_with($rel, '.atlas') || str_ends_with($rel, '.txt')) {
            preg_match_all('#^\s*([^\s:][^:\n]*\.(?:png|jpe?g|webp))\s*$#m', $body, $m);
            $out = [...$out, ...array_map(fn ($p) => $dir.trim($p), $m[1])];
        } elseif (str_ends_with($rel, '.xml') || str_ends_with($rel, '.fnt')) {
            preg_match_all('#\bfile=["\']([^"\']+)["\']#', $body, $m);
            // (Windows-made fonts name the page `.\@multiplier_font.png`: Iron Bank)
            $out = [...$out, ...array_map(fn ($p) => $dir.(string) preg_replace('#^\./#', '', str_replace('\\', '/', $p)), $m[1])];
        } elseif (str_ends_with($rel, '.css')) {
            $out = self::cssUrls($body, $rel);
        }

        return array_values(array_unique(array_map(fn ($p) => self::normalize($p), $out)));
    }

    /**
     * Our page: Betboy's, its hosts left for play() to fill in — the client root
     * {{RG_ROOT}}, the config script {{RG_CONFIG}}, the client config URL
     * {{RG_CLIENTCONFIG}} — and the launch query the client reads set in place
     * (history.replaceState: the page reloading itself would start a new session).
     */
    public static function page(string $html, string $gameId, string $bundleRel): string
    {
        $query = 'gameid='.$gameId.'&channel=web&moneymode=real&partnerid=123&fullscreen=false&ticket='.RelaxLiveClient::TICKET.'&lang=en_GB';
        if (preg_match("#let s = '\\??([^']*gameid=[^']+)'#", $html, $q)) {
            // frame.html: '?session='+params.session+'&gameid=…&lang='+params.lang
            $query = str_contains($q[1], "'+") && preg_match('#&(gameid=[^\']*&lang=)#', $q[1], $f) ? $f[1].'en_GB' : $q[1];
        }
        $title = preg_match('#<title[^>]*>([^<]*)</title>#i', $html, $t) ? $t[1] : $gameId;
        $style = preg_match('#<style>.*?</style>#s', $html, $s) ? $s[0] : '';

        return '<!DOCTYPE html>
<html>
<head>
    <base href="{{RG_ROOT}}"/>
    <meta http-equiv="Content-type" content="text/html; charset=utf-8"/>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, height=device-height, minimum-scale=1, maximum-scale=1, user-scalable=no, minimal-ui">
    <title>'.$title.'</title>
    <link href="style/preload.css" rel="stylesheet">
    <script> window.usesNewPreloader = true;
        window.SECTIONNAME = "rg";
        window.CONFIGURL = "{{RG_CLIENTCONFIG}}";
        (function () { var s = '.json_encode($query, JSON_UNESCAPED_SLASHES).';
            if (location.search.indexOf(s) === -1) { history.replaceState(null, "", location.pathname + "?" + s + "&configurl=" + encodeURIComponent(window.CONFIGURL)); } })();
    </script>
    '.$style.'
</head>
<body>
<div class="PrePreLoader" id="PrePreLoader">
    <div id="relaxLogo"></div>
</div>
<div id="pixi-box"></div>
<script>{{RG_CONFIG}}</script>
<script type="text/javascript" src="'.$bundleRel.'"></script>
<script>
    setTimeout(function() {
        if (window.onPrePreLoaderDone) {
            window.onPrePreLoaderDone();
        } else {
            window.prePreLoaderIsDone = true;
        }
    }, 1500)
    document.getElementById("relaxLogo").style.backgroundImage = "url({{RG_ROOT}}commonStatic/relax_logo.png)";
</script>
</body>
</html>
';
    }
}
