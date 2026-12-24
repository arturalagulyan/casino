<?php

namespace App\Services\GamePlay\PushGaming;

use App\Services\GamePlay\Kkm\StaticMirror;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Mirrors a Push Gaming client off Betboy's static host
 * (`https://static.joker-entry.link/pg/<game>/client/`) — the bundle ($outDir):
 *
 *   index.html     Betboy's launch page: a frame, its src named {{PG_CLIENT}}
 *   client/        the client: index.html (it reads its server, REQUESTURL, and MESHURL off
 *                  its own URL, and its folder too), one script of a hashed name, and every
 *                  file the script and its JSONs name (config/atlases|languages|audio/*.json,
 *                  fonts/, audio/, the atlases' png/ and webp/)
 *   mesh.html, commonStatic/mesh/…   the operator frame the client puts over the game (MESHURL)
 */
class PushGamingMirror extends StaticMirror
{
    public const string HOST = 'https://static.joker-entry.link/pg/';

    private const string FILE = '(?:json|png|webp|jpe?g|gif|svg|ogg|m4a|mp3|mp4|webm|woff2?|ttf|otf|eot|atlas|fnt|css|js|wasm)';

    /**
     * @param  string  $html  the launch page
     * @return array{game: string, title: string, files: int, fetched: int, missing: list<string>}
     */
    public function mirror(string $html, string $outDir, ?callable $progress = null): array
    {
        $outDir = rtrim($outDir, '/');
        $this->reset($outDir, $progress);
        if (! preg_match('#<iframe[^>]+src="('.preg_quote(self::HOST, '#').'([\w-]+)/client/index\.html\?[^"]+)"#', $html, $m)) {
            throw new RuntimeException('Not a Push Gaming launch page: no client frame on the static host');
        }
        [, $src, $game] = $m;
        $base = self::HOST.$game.'/client/';
        $title = preg_match('#<title[^>]*>([^<]*)</title>#i', $html, $t) ? trim(html_entity_decode($t[1])) : $game;

        // 1. the client's page and script
        $page = $this->fetch($base, ['index.html'], $outDir, true, 'client/')['index.html'];
        if (! preg_match('#(?:src=["\']?|jsPath = ")([0-9a-f]{16,}\.js)#', $page, $s)) {
            throw new RuntimeException("{$game}: no script in client/index.html");
        }
        $js = $this->fetch($base, [$s[1]], $outDir, true, 'client/')[$s[1]];

        // 2. the files it names, and those they name
        preg_match_all('#["\'`]((?:[\w@.-]+/)*[\w@.-]+\.'.self::FILE.')["\'`]#', $js, $r);
        $files = array_filter($r[1], fn (string $f) => str_contains($f, '/') || preg_match('#^[0-9a-f]{16,}\.#', $f));
        $bodies = $this->fetch($base, array_values(array_unique($files)), $outDir, false, 'client/');
        for ($depth = 0; $depth < 3 && $bodies !== []; $depth++) {
            $next = [];
            foreach ($bodies as $rel => $body) {
                if (str_ends_with($rel, '.json')) {
                    preg_match_all('#"((?:[\w@.-]+/)*[\w@.-]+\.'.self::FILE.')"#', str_replace('\/', '/', $body), $r);
                    foreach ($r[1] as $f) {
                        // an atlas' images lie beside it; audio/, fonts/ at the client's root
                        $next[] = preg_match('#^(audio|config|fonts)/#', $f) ? $f : self::normalize(dirname($rel).'/'.$f);
                    }
                } elseif (str_ends_with($rel, '.css')) {
                    $next = [...$next, ...self::cssUrls($body, $rel)];
                }
            }
            $bodies = $this->fetch($base, array_values(array_unique($next)), $outDir, false, 'client/');
        }
        if (count(preg_grep('#^client/.+\.(webp|png|jpe?g)$#', array_keys($this->written)) ?: []) === 0) {
            throw new RuntimeException("{$game}: no images found in the client");
        }

        // phones ask for the pictures at half size, which the host lacks for some games: they get the next size
        if (! $this->hasHalfSize($js, $outDir)) {
            File::put("{$outDir}/client/{$s[1]}", (string) preg_replace(['#("scales":\{[^}]*"50":)true#', '#("scales":\{"75":)(?:false|0)\}#'], ['$1false', '$1true}'], $js));
        }

        // 3. the operator frame
        $mesh = $this->fetch(self::HOST, ['mesh.html'], $outDir, true)['mesh.html'];
        $static = '/pg/commonStatic/';
        preg_match_all('#(?:src|href)="'.preg_quote($static, '#').'([^"?]+)#', $mesh, $r);
        $css = $this->fetch(self::HOST, array_map(fn ($f) => "commonStatic/{$f}", $r[1]), $outDir, false);
        foreach ($css as $rel => $body) {
            if (str_ends_with($rel, '.css')) {
                $this->fetch(self::HOST, self::cssUrls($body, $rel), $outDir, false);
            }
        }
        File::put("{$outDir}/mesh.html", str_replace($static, 'commonStatic/', $mesh));

        // 4. the launch page: its frame left for play() to fill in
        $page = str_replace($src, '{{PG_CLIENT}}', $html);
        $page = (string) preg_replace('#<script>\(function\(\)\{function c\(\).*?</script>(<script></script>)?#s', '', $page);
        if (preg_match('#joker-entry|betboy|__CF\$cv#i', $page)) {
            throw new RuntimeException("{$game}: the launch page still names Betboy's hosts");
        }
        File::put("{$outDir}/index.html", $page);
        $this->assertAnswered();

        return ['game' => $game, 'title' => $title] + $this->summary();
    }

    /** Whether every half-size atlas the script names is here with its pictures. */
    private function hasHalfSize(string $js, string $outDir): bool
    {
        preg_match_all('#"50":"(config/atlases/[0-9a-f]+\.json)"#', $js, $m);
        foreach (array_unique($m[1]) as $atlas) {
            $file = "{$outDir}/client/{$atlas}";
            if (! File::exists($file)) {
                return false;
            }
            preg_match_all('#"([\w@./-]+\.webp)"#', str_replace('\/', '/', File::get($file)), $r);
            foreach ($r[1] as $f) {
                if (! File::exists("{$outDir}/client/".self::normalize("config/atlases/{$f}"))) {
                    return false;
                }
            }
        }

        return true;
    }
}
