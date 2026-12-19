<?php

namespace App\Services\GamePlay\Hacksaw;

use App\Services\GamePlay\Kkm\StaticMirror;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Mirrors a Hacksaw Gaming client off Betboy's static host
 * (`https://static.joker-entry.link/hs/<game>/`) — the bundle ($outDir):
 *
 *   index.html     Betboy's launch page: its <base> named {{HS_ROOT}} and its query
 *                  (window.location.search2: RGS env, currency, token…) {{HS_SEARCH}};
 *                  Cloudflare's beacon dropped
 *   the code the page names (casino/hacksaw-casino.min.js, ui/hacksaw-ui.min.js, main.js,
 *   ui.min.css, vendor/…), meta.json, dependencies.json, the asset tree assets/desc.json
 *   lists (every file), the locales casino/desc-locale.json lists, the rules template
 *   (gameinfoassets/templates/en-us/…) and its pictures, fonts the stylesheets name
 *   integrations/currency/currencies.json   the currency formats — the client asks the host
 *                  root for /hs/integrations/currency/: pointed here instead
 */
class HacksawMirror extends StaticMirror
{
    public const string HOST = 'https://static.joker-entry.link/hs/';

    /** Files every client loads that no manifest lists. */
    private const array FIXED = ['meta.json', 'dependencies.json', 'casino/desc-locale.json', 'assets/desc.json', 'scenarios/scenarios.json',
        'gameinfoassets/templates/en-us/en-us-gameinfo.html', 'locale/en-us/en-us.json', 'casino/locale/en-us/en-us.json', 'favicon.ico',
        // the UI's own fonts, by language: "en" in older builds, "en-us" in newer
        'casino/fonts/localized/en/hacksawui_regular.ttf', 'casino/fonts/localized/en/hacksawui_bold.ttf',
        'casino/fonts/localized/en-us/hacksawui_regular.ttf', 'casino/fonts/localized/en-us/hacksawui_bold.ttf'];

    /**
     * @param  string  $html  the launch page (the client itself)
     * @return array{game: string, title: string, files: int, fetched: int, missing: list<string>}
     */
    public function mirror(string $html, string $outDir, ?callable $progress = null): array
    {
        $outDir = rtrim($outDir, '/');
        $this->reset($outDir, $progress);
        if (! preg_match('#<base href=["\']'.preg_quote(self::HOST, '#').'([\w-]+)/["\']\s*/?>#', $html, $b)) {
            throw new RuntimeException('Not a Hacksaw launch page: no <base> on the static host');
        }
        $game = $b[1];
        $base = self::HOST.$game.'/';
        $title = preg_match('#<title[^>]*>([^<]*)</title>#i', $html, $t) ? trim(html_entity_decode($t[1])) : $game;

        // 1. the code the page names, and the files every client loads
        preg_match_all('#(?:src|href)=["\'](?!https?:|//|data:|javascript:)([\w./-]+?)(?:\?[^"\']*)?["\']#', $html, $m);
        $code = $this->fetch($base, array_values(array_unique($m[1])), $outDir, false);
        foreach (['casino/hacksaw-casino.min.js', 'ui/hacksaw-ui.min.js', 'main.js'] as $must) {
            if (! isset($this->written[$must])) {
                throw new RuntimeException("{$game}: {$must} not on the host");
            }
        }
        $fixed = $this->fetch($base, self::FIXED, $outDir, false);
        if (! isset($fixed['assets/desc.json'])) {
            throw new RuntimeException("{$game}: no assets/desc.json");
        }

        // 2. what the manifests and the code name
        $files = self::tree((array) json_decode($fixed['assets/desc.json'], true));
        foreach ((array) json_decode($fixed['casino/desc-locale.json'] ?? '[]', true) as $node) {
            $files = [...$files, ...self::tree((array) $node)];
        }
        if (count(array_filter($files, fn (string $f) => preg_match('#^assets/.+\.(png|jpe?g|webp|basis|ktx2)$#', $f))) === 0) {
            throw new RuntimeException("{$game}: assets/desc.json lists no images");
        }
        foreach ($code as $rel => $body) {
            if (str_ends_with($rel, '.js')) {
                preg_match_all('#"((?:gameinfoassets|preloader|vendor|assets|locale|casino|scenarios)/[\w./-]+\.(?:png|jpe?g|webp|json|js|wasm|html|css|ttf|woff2?))"#', $body, $r);
                $files = [...$files, ...$r[1]];
            } elseif (str_ends_with($rel, '.css')) {
                $files = [...$files, ...self::cssUrls($body, $rel)];
            }
        }
        $files = [...$files, ...self::cssUrls(implode("\n", self::inlineStyles($html)), 'index.html')];
        $more = $this->fetch($base, array_values(array_unique($files)), $outDir, false);
        // the rules screen's pictures, stylesheets' fonts
        $next = [];
        foreach ([...$fixed, ...$more] as $rel => $body) {
            if (str_ends_with($rel, '.html')) {
                // the UI shows a rules picture as gameinfoassets/<its file name> (older templates: src="../../rocket1.png")
                preg_match_all('#<img[^>]*\ssrc=["\'](?!https?:|//|data:)([^"\']+\.(?:png|jpe?g|webp|gif|svg))["\']#i', $body, $r);
                $next = [...$next, ...array_map(fn ($p) => 'gameinfoassets/'.basename($p), $r[1])];
                preg_match_all('#href=["\'](?!https?:|//|data:)([\w./-]+\.css)["\']#', $body, $r);
                $next = [...$next, ...array_map(fn ($p) => self::normalize($p), $r[1])];
            } elseif (str_ends_with($rel, '.css')) {
                $next = [...$next, ...self::cssUrls($body, $rel)];
            }
        }
        $this->fetch($base, array_values(array_unique($next)), $outDir, false);

        // 3. currency formats, beside the game (the client's root-relative /hs/integrations/currency → relative)
        $this->fetch(self::HOST, ['integrations/currency/currencies.json'], $outDir, true);
        $casino = "{$outDir}/casino/hacksaw-casino.min.js";
        $js = (string) File::get($casino);
        // (older builds carry their currency table inside: nothing to point)
        $patched = str_replace('"/hs/integrations/currency"', '"integrations/currency"', $js, $n);
        if ($n === 0 && str_contains($js, 'integrations/currency')) {
            throw new RuntimeException("{$game}: hacksaw-casino.min.js names its currency formats some other way");
        }
        File::put($casino, $patched);

        // 4. the page: the hosts left for play() to fill in
        $page = str_replace($b[0], '<base href="{{HS_ROOT}}" />', $html);
        $page = (string) preg_replace('#window\.location\.search2\s*=\s*"[^"]*"#', 'window.location.search2 = "{{HS_SEARCH}}"', $page, 1, $n);
        if ($n !== 1) {
            throw new RuntimeException("{$game}: no window.location.search2 in the launch page");
        }
        $page = (string) preg_replace('#<script>\(function\(\)\{function c\(\).*?</script>(<script></script>)?#s', '', $page);
        if (preg_match('#joker-entry|betboy|__CF\$cv#i', $page)) {
            throw new RuntimeException("{$game}: the launch page still names Betboy's hosts");
        }
        File::put("{$outDir}/index.html", $page);

        return ['game' => $game, 'title' => $title] + $this->summary();
    }

    /**
     * The files of a desc.json-style tree ({path, children: […]} / {path, type: file}).
     *
     * @param  array<string, mixed>  $node
     * @return list<string>
     */
    public static function tree(array $node): array
    {
        $out = [];
        if (isset($node['children']) && is_array($node['children'])) {
            foreach ($node['children'] as $child) {
                $out = [...$out, ...self::tree((array) $child)];
            }
        } elseif (is_string($node['path'] ?? null) && ($node['type'] ?? 'file') === 'file') {
            $out[] = self::normalize($node['path']);
        }

        return $out;
    }

    /** @return list<string> */
    private static function inlineStyles(string $html): array
    {
        preg_match_all('#<style[^>]*>(.*?)</style>#is', $html, $m);

        return $m[1];
    }
}
