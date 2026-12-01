<?php

namespace App\Services\GamePlay\Playson;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Mirrors a Playson HTML5 client off Betboy's static host
 * (`https://static.joker-entry.link/ps/<id>//games/<game>/`).
 *
 * Per game — the bundle ($outDir):
 *
 *   index.html                  Betboy's launch page (the client itself), its
 *                               static host named {{PS_BASE}} / {{PS_ROOT}} and
 *                               its game server {{PS_SERVER}} — play() fills them in
 *   games/<game>/launcher.js, game.js
 *   games/<game>/res/<bundle>/<sha256>.<ext>
 *                               the game's own resource bundles (game-main,
 *                               paytable, game-big-win, …)
 *   media/js/jquery-1.11.1.min.js
 *
 * Shared by every Playson game ($sharedDir, served when a bundle lacks a path):
 *
 *   res/<bundle>/<sha256>.<ext> the platform's resource bundles (`"site":"common"`:
 *                               preloader, UI, fonts, gift spins, …) — the same
 *                               content-addressed names in every game folder
 *
 * The file list: the resource manifests launcher.js and game.js embed
 * (`"<bundle>":{"group":…,"site":…,"resources":[{"size":…,"files":"res/…","path":…}]}`).
 * Skipped: the promotions groups (tournaments, races, daily drops, power
 * blast) — never offered here.
 */
class PlaysonMirror
{
    public const string HOST = 'https://static.joker-entry.link/';

    private const int CONCURRENCY = 16;

    /** manifest groups never mirrored */
    private const array SKIP_GROUPS = ['tournaments', 'short-races', 'turbo-races', 'daily-drops', 'power-blast'];

    private int $fetched = 0;

    private int $reused = 0;

    /** @var list<string> */
    private array $missing = [];

    /** @var (callable(string): void)|null */
    private $progress;

    /**
     * @param  string  $html  Betboy's launch page
     * @return array{game: string, folder: string, files: int, shared: int, fetched: int, reused: int, missing: list<string>, title: string}
     */
    public function mirror(string $html, string $outDir, ?callable $progress = null): array
    {
        $outDir = rtrim($outDir, '/');
        $shared = self::sharedDir();
        $this->progress = $progress;
        $this->fetched = $this->reused = 0;
        $this->missing = [];
        File::deleteDirectory($outDir);
        File::ensureDirectoryExists($outDir);
        File::ensureDirectoryExists($shared);

        // 1. the page names the game's folder on the static host
        if (! preg_match('#<base\s+href="'.preg_quote(self::HOST, '#').'(ps/[a-z0-9_]+/+games/([a-z0-9_]+)/)"#i', $html, $m)) {
            throw new RuntimeException('Not a Playson launch page: no <base> on the static host');
        }
        [, $folder, $game] = $m;
        $title = preg_match('#<title>([^<]*)</title>#i', $html, $t) ? trim(html_entity_decode($t[1])) : $game;
        $script = preg_match('#gamescript:\s*"([^"]+)"#', $html, $g) ? $g[1] : 'game.js';

        // 2. the client's code — the bundle's own files
        $local = "{$outDir}/games/{$game}";
        $this->fetch(self::HOST.$folder, ['launcher.js', $script], $local, true);
        $this->fetch(self::HOST, ['media/js/jquery-1.11.1.min.js'], $outDir, true);
        // older launchers read the partner config `../../configs/<config_id>.json` (from the game's folder)
        if (str_contains((string) file_get_contents("{$local}/launcher.js"), '"../../configs/"')
            && preg_match('#config_id=([\w-]+)#', $html, $cid)) {
            $this->fetch(self::HOST.(string) preg_replace('#games/[a-z0-9_]+/$#', '', $folder), ["configs/{$cid[1]}.json"], $outDir, true);
        }

        // 3. every resource the manifests name: the game's into the bundle, the platform's into the shared store
        $own = $common = [];
        foreach (['launcher.js', $script] as $js) {
            foreach (self::manifest((string) file_get_contents("{$local}/{$js}")) as $file => $site) {
                if ($site === 'common') {
                    $common[$file] = true;
                } else {
                    $own[$file] = true;
                }
            }
        }
        if ($own === []) {
            throw new RuntimeException("{$game}: the client's manifest lists no game resources");
        }
        $common = array_diff_key($common, $own);
        $this->fetch(self::HOST.$folder, array_keys($own), $local, false);
        $this->fetch(self::HOST.$folder, array_keys($common), $shared, false);

        // 4. the page: the hosts left for play() to fill in
        $page = str_replace('<base href="'.self::HOST.$folder.'"', '<base href="{{PS_BASE}}"', $html);
        $page = str_replace('src="/media/js/', 'src="{{PS_ROOT}}media/js/', $page);
        // the bonus buy: never recorded, so never offered (its button is gated by partner.buyFeature)
        $page = (string) preg_replace('/\bpartner:\s*\{/', "partner: {\n        \"buyFeature\": false,", $page, 1, $buy);
        if ($buy !== 1) {
            throw new RuntimeException("{$game}: no playsonConfig.partner in the launch page");
        }
        // Datadog's browser logs / RUM: the page loads them, nothing turns them on
        $page = (string) preg_replace("#'".preg_quote(self::HOST, '#')."ps/commonStatic/+datadog-[a-z0-9-]+\.js'#", "'data:text/javascript,'", $page);
        $page = (string) preg_replace('#https?://[a-z0-9]+\.joker-entry\.link/skvCore/WebEngine\.php#', '{{PS_SERVER}}', $page);
        if (str_contains($page, 'joker-entry.link')) {
            $left = preg_match_all('#https?://[a-z0-9.-]*joker-entry\.link[^\'"\s]*#', $page, $l) ? implode(', ', array_unique($l[0])) : '';
            throw new RuntimeException("{$game}: the launch page still names Betboy's hosts: {$left}");
        }
        File::put("{$outDir}/index.html", $page);

        return [
            'game' => $game, 'folder' => $folder, 'title' => $title,
            'files' => count($own) + 4, 'shared' => count($common),
            'fetched' => $this->fetched, 'reused' => $this->reused,
            'missing' => array_values(array_unique($this->missing)),
        ];
    }

    /**
     * The resource files a client manifest names, with their bundle's site
     * (`common` = the platform's, else the game's). Promotions are left out.
     *
     * @return array<string, string> file (`res/<bundle>/<hash>.<ext>`) => site
     */
    public static function manifest(string $js): array
    {
        preg_match_all('#"([\w-]+)":\{(?="(?:site|group)":)#', $js, $heads, PREG_OFFSET_CAPTURE);
        $out = [];
        $n = count($heads[0]);
        for ($i = 0; $i < $n; $i++) {
            $start = $heads[0][$i][1];
            $chunk = substr($js, $start, ($i + 1 < $n ? $heads[0][$i + 1][1] : strlen($js)) - $start);
            $head = substr($chunk, 0, 160);
            $group = preg_match('#"group":"([^"]*)"#', $head, $g) ? $g[1] : '';
            if (in_array($group, self::SKIP_GROUPS, true)) {
                continue;
            }
            $site = preg_match('#"site":"([^"]*)"#', $head, $s) ? $s[1] : 'game';
            preg_match_all('#"files":("(?:[^"\\\\]|\\\\.)*"|\[[^\]]*\])#', $chunk, $f);
            foreach ($f[1] as $files) {
                foreach ((array) json_decode($files, true) as $file) {
                    if (is_string($file) && preg_match('#^res/[\w-]+/[\w./-]+$#', $file) && ! str_contains($file, '..')) {
                        $out[$file] ??= $site;
                    }
                }
            }
        }

        return $out;
    }

    /** The shared store every Playson game's bundle falls back to. */
    public static function sharedDir(): string
    {
        return storage_path('app/game-shared/playson');
    }

    /** A bundle path's file in the shared store (`games/<game>/res/<bundle>/<file>`), if there. */
    public static function shared(string $path): ?string
    {
        if (! preg_match('#(?:^|(?:^|/)games/[\w-]+/)(res/[\w-]+/[\w./-]+)$#', str_replace('\\', '/', $path), $m) || str_contains($m[1], '..')) {
            return null;
        }
        $file = self::sharedDir().'/'.$m[1];

        return is_file($file) ? $file : null;
    }

    /**
     * Download `$rels` (relative to `$base`) into `$dir`, 16 at a time. Files
     * already there are kept (content-addressed names never change), unless
     * `$refresh`; a miss is fatal when `$required`.
     *
     * @param  list<string>  $rels
     */
    private function fetch(string $base, array $rels, string $dir, bool $required, bool $refresh = false): void
    {
        $todo = [];
        foreach ($rels as $rel) {
            if (! $refresh && is_file("{$dir}/{$rel}") && filesize("{$dir}/{$rel}") > 0) {
                $this->reused++;
            } else {
                $todo[] = $rel;
            }
        }
        foreach (array_chunk($todo, self::CONCURRENCY) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $rel) => $pool->as($rel)->withUserAgent('Mozilla/5.0')->timeout(120)
                    ->retry(3, 1000, fn ($e) => ! $e instanceof RequestException || $e->response->serverError(), throw: false)
                    ->get($base.$rel),
                $chunk,
            ));
            foreach ($chunk as $rel) {
                $r = $responses[$rel] ?? null;
                if (! $r instanceof \Illuminate\Http\Client\Response || ! $r->successful()) {
                    if ($required) {
                        throw new RuntimeException("{$base}{$rel}: ".($r instanceof \Illuminate\Http\Client\Response ? 'HTTP '.$r->status() : 'no response'));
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
