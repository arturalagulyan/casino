<?php

namespace App\Services\GamePlay\Kkm;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Mirrors a Konami "All Aboard" (OGS, Phaser) client off Betboy's static host
 * (`https://static.joker-entry.link/knm/`). Its loader builds the paths in code,
 * so the list is what the page loads in headless Chromium
 * (resources/konami/capture.cjs: the preload, a few spins). The bundle keeps
 * the host's layout — the code finds the shared files at
 * `GAMESTATIC + "../../knm/commonStaticNew/"`:
 *
 *   index.html                  Betboy's launch page, the static host named {{OGS_ROOT}}
 *                               and its game server (ENDPOINT) {{OGS_SERVER}} — play() fills them in
 *   knm/<game>/…                the game: output.min.js, package.json, assets
 *   knm/commonStaticNew/…       the shared libraries and panel
 */
class KonamiOgsMirror extends StaticMirror
{
    public const string HOST = 'https://static.joker-entry.link/';

    /**
     * @param  string  $html  Betboy's launch page
     * @return array{game: string, title: string, files: int, fetched: int, missing: list<string>}
     */
    public function mirror(string $html, string $launch, string $outDir, ?callable $progress = null): array
    {
        $outDir = rtrim($outDir, '/');
        $this->reset($outDir, $progress);
        if (! preg_match('#window\.GAMESTATIC = "'.preg_quote(self::HOST, '#').'knm/(\w+)/"#', $html, $g)) {
            throw new RuntimeException('Not an All Aboard launch page: no GAMESTATIC on the static host');
        }
        $game = $g[1];
        $title = preg_match('#<title[^>]*>([^<]*)</title>#i', $html, $t) ? trim(html_entity_decode($t[1])) : $game;

        $rels = [];
        foreach ($this->capture($launch) as $r) {
            $url = (string) ($r['url'] ?? '');
            if (str_starts_with($url, self::HOST.'knm/') && ($r['method'] ?? 'GET') === 'GET') {
                $rels[] = self::normalize(rawurldecode((string) parse_url(substr($url, strlen(self::HOST)), PHP_URL_PATH)));
            }
        }
        $rels = array_values(array_unique($rels));
        if (! in_array("knm/{$game}/output.min.js", $rels, true) || count($rels) < 30) {
            throw new RuntimeException("{$game}: the page loaded too little in the capture (".count($rels).' files)');
        }
        $this->fetch(self::HOST, $rels, $outDir, false);
        $js = "{$outDir}/knm/{$game}/output.min.js";
        if (! is_file($js)) {
            throw new RuntimeException("{$game}: output.min.js not fetched");
        }
        // the shared files are `"../" + "../../knm/commonStaticNew/"` from the loader's base (the game's
        // folder, knm/<game>/): three folders up, one past the host's root, where `..` stops — here the
        // bundle sits under /games/<code>~vN/, so one `../` fewer lands on its knm/commonStaticNew/
        $code = (string) file_get_contents($js);
        $fixed = str_replace('+"../../knm/commonStaticNew/', '+"../knm/commonStaticNew/', $code, $n);
        if ($n === 0) {
            throw new RuntimeException("{$game}: the client doesn't name the shared files as expected");
        }
        File::put($js, $fixed);

        $page = (string) preg_replace('#window\.ENDPOINT = "https://[^"]+";#', 'window.ENDPOINT = "{{OGS_SERVER}}";', $html, 1, $n);
        if ($n !== 1) {
            throw new RuntimeException("{$game}: no ENDPOINT in the launch page");
        }
        $page = str_replace(self::HOST, '{{OGS_ROOT}}', $page);
        if (str_contains($page, 'joker-entry.link')) {
            throw new RuntimeException("{$game}: the launch page still names Betboy's hosts");
        }
        File::put("{$outDir}/index.html", $page);

        return ['game' => $game, 'title' => $title] + $this->summary();
    }

    /** @return list<array<string, mixed>> what the page requested */
    private function capture(string $launch): array
    {
        $out = storage_path('app/tmp/konami-capture-'.bin2hex(random_bytes(4)).'.json');
        File::ensureDirectoryExists(dirname($out));
        $result = Process::timeout(600)
            ->env(['KONAMI_PLAYWRIGHT' => (string) config('services.microgaming.playwright', '/opt/pw/node_modules')])
            ->run(['node', resource_path('konami/capture.cjs'), $launch, $out]);
        if (! is_file($out)) {
            throw new RuntimeException('All Aboard capture failed: '.mb_strimwidth($result->errorOutput(), 0, 300));
        }
        $data = (array) json_decode((string) file_get_contents($out), true);
        File::delete($out);

        return (array) ($data['requests'] ?? []);
    }
}
