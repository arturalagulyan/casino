<?php

namespace App\Services\GamePlay\Keno;

use App\Services\GamePlay\Kkm\StaticMirror;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Keno Austria's client off Betboy's static host (`as/<game>/`): the launch page
 * loads its stylesheets, scripts, language file and print frame from `datasrc`
 * (loadStyle / loadScript / loadLan / loadIFrame), and those load images by
 * `host+"res/…"`. Followed: those calls, every literal `res/…` path in the
 * scripts, stylesheets and print frame, `url(…)` in stylesheets, and paths built
 * as `"res/…/H"+(i+1)+".png"` (tried 0–30; misses left out quietly).
 *
 * The page becomes index.html with `datasrc` = {{KENO_ROOT}} (the bundle) and
 * SESSION = {{KENO_SERVER}}? (GameAssetController fills both in).
 */
class KenoMirror extends StaticMirror
{
    public const string HOST = 'https://static.joker-entry.link/as/';

    private const string EXT = 'png|jpe?g|gif|svg|webp|mp3|ogg|wav|m4a|woff2?|ttf|otf|css|js|html|json';

    /** Language files tried besides EN (the page asks for ?ln=…, EN when absent) */
    private const array LANGUAGES = ['DE', 'IT', 'FR', 'ES', 'SR', 'HR', 'SL', 'BS', 'MK', 'AL', 'TR', 'RU', 'HU', 'RO', 'PL', 'CZ', 'SK', 'GR', 'BG', 'PT', 'NL', 'ME', 'AR'];

    /**
     * @param  string  $html  the launch page
     * @return array{game: string, files: int, fetched: int, missing: list<string>}
     */
    public function mirror(string $html, string $outDir, ?callable $progress = null): array
    {
        $outDir = rtrim($outDir, '/');
        $this->reset($outDir, $progress);
        if (! preg_match('#var datasrc\s*=\s*"'.preg_quote(self::HOST, '#').'([\w-]+)/";#', $html, $g)) {
            throw new RuntimeException('Not a Keno Austria launch page: no datasrc on the static host');
        }
        $game = $g[1];
        $base = self::HOST.$game.'/';

        // 1. what the page loads
        preg_match_all('#load(?:Script|Style|IFrame)\(\s*host\s*\+\s*[\'"]([^\'"]+)[\'"]#', $html, $m);
        $named = array_merge($m[1], ['lan/EN.js'], self::cssUrls($html, 'index.html'));
        $queue = $this->fetch($base, array_values(array_unique($named)), $outDir, true);
        $this->fetch($base, array_map(fn (string $l) => "lan/{$l}.js", self::LANGUAGES), $outDir, false);
        $this->missing = [];   // languages it lacks are no loss: EN stands in
        if (preg_match('#href="\./(icon_\d+\.png)"#', $html, $icon)) {   // the home-screen icon (not on the host today)
            $this->fetch($base, [$icon[1]], $outDir, false);
        }

        // 2. what those name, followed through
        $tried = [];
        for ($round = 0; $queue !== [] && $round < 5; $round++) {
            $next = [];
            $guesses = [];
            foreach ($queue as $rel => $body) {
                [$found, $guessed] = self::references($rel, $body);
                array_push($next, ...$found);
                array_push($guesses, ...$guessed);
            }
            $tried = array_merge($tried, $guesses);
            $queue = $this->fetch($base, array_values(array_unique(array_merge($next, $guesses))), $outDir, false);
        }
        $this->missing = array_values(array_diff($this->missing, $tried));

        // 3. the page
        $page = (string) preg_replace('#var SESSION = "[^"]*";#', 'var SESSION = "{{KENO_SERVER}}?";', $html, 1, $n1);
        $page = (string) preg_replace('#var datasrc\s*=\s*"[^"]*";#', 'var datasrc="{{KENO_ROOT}}";', $page, 1, $n2);
        $page = str_replace('href="./icon_', 'href="{{KENO_ROOT}}icon_', $page);
        if ($n1 !== 1 || $n2 !== 1 || str_contains($page, 'joker-entry')) {
            throw new RuntimeException("{$game}: the page's SESSION / datasrc not where expected");
        }
        File::put("{$outDir}/index.html", $page);

        return ['game' => $game, 'files' => count($this->written) + 1, 'fetched' => $this->fetched, 'missing' => $this->missing];
    }

    /**
     * Paths a fetched file names, and paths guessed from ones it builds.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function references(string $rel, string $body): array
    {
        $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
        if (! in_array($ext, ['js', 'css', 'html'], true)) {
            return [[], []];
        }
        preg_match_all('#["\'](?:\./)?(res/[^"\'\s?]+?\.(?:'.self::EXT.'))["\']#i', $body, $m);
        $found = $m[1];
        if ($ext === 'css' || $ext === 'html') {   // stylesheets, and the print frame's <style> (its barcode font)
            $found = array_merge($found, self::cssUrls($body, $rel));
        }
        $guessed = [];
        preg_match_all('#["\'](res/[^"\'\s]*?)["\']\s*\+\s*[^+;"\']{1,30}\+\s*["\'](\.(?:png|jpe?g|gif|mp3|ogg))["\']#i', $body, $c, PREG_SET_ORDER);
        foreach ($c as $x) {
            for ($i = 0; $i <= 30; $i++) {
                $guessed[] = $x[1].$i.$x[2];
            }
        }

        return [array_values(array_filter(array_unique($found), fn (string $p) => ! str_contains($p, '..'))), $guessed];
    }
}
