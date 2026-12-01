<?php

namespace App\Services\GamePlay\Crash;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Mirrors a crash game's client off Betboy's static host
 * (`https://static.joker-entry.link/<root>`), the files at their static-host
 * paths in the bundle:
 *
 *   aviator    sp/aviator_spribe/   Spribe's Angular app (one bundle, assets/…)
 *   rocketman  eb/rocketman_elbet/  Elbet's React app (static/js|css|media, lazy chunks)
 *   jetx       sg/                  SmartSoft's page scripts, cache/b16/JetXStg3/Content/…,
 *                                   plus the session host's WebResource / ScriptResource /
 *                                   Locale pages (fixed scripts) saved as files
 *   plinko     st/                  Stake's SvelteKit app (_app/…)
 *
 * The file list: what the page names, then a crawl — every quoted path with an
 * asset extension in the scripts and stylesheets fetched (tried against the
 * file's folder and each folder above it up to the root; what exists is kept),
 * CSS url()s, and webpack's lazy-chunk maps.
 *
 * index.html: Betboy's launch page with its hosts left for play() to fill:
 * {{CRASH_ROOT}} (the bundle), {{CRASH_SESSION}} (/crash/{session}),
 * {{CRASH_SOCKET}} (game:socket) and {{CRASH_TOKEN}}.
 */
class CrashMirror
{
    public const string HOST = 'https://static.joker-entry.link/';

    public const array ROOTS = ['aviator' => 'sp/aviator_spribe/', 'rocketman' => 'eb/rocketman_elbet/', 'jetx' => 'sg/', 'plinko' => 'st/'];

    private const int CONCURRENCY = 16;

    private const string ASSET = 'png|jpe?g|webp|gif|svg|ico|mp3|ogg|m4a|wav|webm|mp4|json|js|mjs|css|atlas|txt|ttf|otf|woff2?|eot|fnt|xml|skel|ktx2|basis|bin|wasm|webmanifest';

    /** @var array<string, bool> path => exists */
    private array $seen = [];

    private int $fetched = 0;

    /** @var (callable(string): void)|null */
    private $progress;

    /**
     * @return array{files: int, fetched: int, title: string}
     */
    public function mirror(string $kind, string $html, string $launch, string $outDir, ?callable $progress = null): array
    {
        $root = self::ROOTS[$kind] ?? throw new RuntimeException("Unknown crash game kind {$kind}");
        $this->progress = $progress;
        $this->seen = [];
        $this->fetched = 0;
        $outDir = rtrim($outDir, '/');
        File::deleteDirectory($outDir);
        File::ensureDirectoryExists($outDir);
        $origin = rtrim((string) preg_replace('#^(https?://[^/]+).*$#', '$1', $launch), '/');
        $sessionHost = (string) parse_url($origin, PHP_URL_HOST);
        $sid = explode('.', $sessionHost)[0];
        $title = preg_match('#<title>([^<]*)</title>#i', $html, $t) ? trim(html_entity_decode($t[1])) : $kind;

        // 1. the page: its session-host scripts (JetX) saved as files, every host made a placeholder
        $page = $html;
        if ($kind === 'jetx') {
            $page = $this->jetxScripts($page, $origin, $outDir);
        }
        $page = $this->placeholders($kind, $page, $origin, $sid);

        // 2. the files the page names, then everything they name
        $queue = [];
        preg_match_all('#\{\{CRASH_ROOT\}\}([^"\'\s<>)]+)#', $page, $abs);
        foreach ($abs[1] as $p) {
            $queue[] = self::normalize(html_entity_decode($p));
        }
        $base = preg_match('#<base\s+href="\{\{CRASH_ROOT\}\}([^"]*)"#i', $page, $b) ? $b[1] : $root;
        preg_match_all('#\b(?:src|href)="(?!\{\{|https?:|data:|javascript:|\#|//)([^"]+)"#i', $page, $rel);
        foreach ($rel[1] as $p) {
            $queue[] = self::normalize($base.html_entity_decode($p));
        }
        foreach ($this->text($page) as $cand) {
            foreach ($this->resolve($cand, $base, $root) as $p) {
                $queue[] = $p;
            }
        }
        // what the clients put together at run time ("assets/sounds/" + name): the files
        // seen loading in real sessions, resources/crash/<kind>-files.txt
        foreach (self::seeds($kind) as $p) {
            $queue[] = $p;
        }
        $queue = array_values(array_unique(array_filter($queue, fn (string $p) => str_starts_with($p, $root) && ! str_ends_with($p, '/'))));

        while ($queue !== []) {
            $found = [];
            foreach (array_chunk($queue, self::CONCURRENCY) as $chunk) {
                foreach ($this->download($chunk, $outDir) as $path => $body) {
                    if (preg_match('/\.(js|mjs|css|json|html|atlas|txt|fnt|xml)$/i', $path)) {
                        foreach ($this->refs($path, $body, $root) as $p) {
                            $found[$p] = true;
                        }
                    }
                }
            }
            $queue = array_values(array_filter(array_keys($found), fn (string $p) => ! isset($this->seen[$p])));
        }
        if ($kind === 'jetx' && ! ($this->seen['sg/cache/b16/JetXStg3/Content/Scripts/JetX.light.js'] ?? false)) {
            throw new RuntimeException('JetX: the client script was not mirrored');
        }

        if (preg_match_all('#https?://[a-z0-9.-]*joker-entry\.link[^\'"\s<>]*#', $page, $left)) {
            throw new RuntimeException("{$kind}: the launch page still names Betboy's hosts: ".implode(', ', array_slice(array_unique($left[0]), 0, 5)));
        }
        File::put("{$outDir}/index.html", $page);

        return ['files' => count(array_filter($this->seen)) + 1, 'fetched' => $this->fetched, 'title' => $title];
    }

    /** Betboy's hosts in the launch page → placeholders play() fills in. */
    private function placeholders(string $kind, string $page, string $origin, string $sid): string
    {
        $q = preg_quote($origin, '#');
        $host = preg_quote((string) parse_url($origin, PHP_URL_HOST), '#');
        // Betboy's proxy rewrote www.w3.org (SVG namespaces) to the session host
        $page = (string) preg_replace('#http://www\.'.$host.'/#', 'http://www.w3.org/', $page);
        $page = match ($kind) {
            'aviator' => strtr($page, [
                'wss://'.parse_url($origin, PHP_URL_HOST).'/sp/aviator_spribe/server/websocket' => '{{CRASH_SOCKET}}/sp/aviator_spribe/server/websocket',
                $origin.'/sp/' => '{{CRASH_SESSION}}/sp/',
                '"'.$sid.'&&' => '"player&&',
            ]),
            'rocketman' => (string) preg_replace('#wss://'.$host.'/eb/rocketman_elbet/ws#', '{{CRASH_SOCKET}}/eb/rocketman_elbet/ws', $page),
            'plinko' => str_replace($origin.'/st/ws', '{{CRASH_SESSION}}/st/ws', $page),
            'jetx' => (string) preg_replace(
                ['#window\.BASEURL\s*=\s*"'.$q.'"#', '#"token":\s*"[0-9a-f-]{36}"#', '#window\.token\s*=\s*"[0-9a-f-]{36}"#', '#https?://www\.'.$host.'/[^"\']*#'],
                ['window.BASEURL = "{{CRASH_SESSION}}"', '"token": "{{CRASH_TOKEN}}"', 'window.token = "{{CRASH_TOKEN}}"', ''],
                $page),
        };
        // what's left on the session host is the static client (it redirects there)
        $page = str_replace($origin.'/', '{{CRASH_ROOT}}', $page);
        $page = str_replace(self::HOST, '{{CRASH_ROOT}}', $page);
        $page = str_replace('"'.$sid.'"', '"player"', $page);

        // `…/eb/rocketman_elbet//static/…`: one slash
        return (string) preg_replace_callback('#\{\{CRASH_ROOT\}\}[^"\'\s<>]+#', fn (array $m) => (string) preg_replace('#/{2,}#', '/', $m[0]), $page);
    }

    /**
     * JetX's ASP.NET script handlers on the session host (WebResource.php,
     * ScriptResource.php, Locale.php — the same scripts every launch) saved as
     * plain files, the page pointed at them.
     */
    private function jetxScripts(string $page, string $origin, string $outDir): string
    {
        $q = preg_quote($origin, '#');
        $n = 0;

        return (string) preg_replace_callback('#'.$q.'/sg/(JetXDemo/(?:content/Scripts/)?)(WebResource|ScriptResource|Locale)\.php\?[^"\']*#',
            function (array $m) use ($outDir, &$n) {
                $url = html_entity_decode($m[0]);
                $r = Http::withUserAgent('Mozilla/5.0')->timeout(60)->retry(3, 1000, throw: false)->get($url);
                if (! $r->successful()) {
                    throw new RuntimeException("JetX: {$url} — HTTP {$r->status()}");
                }
                $rel = 'sg/'.$m[1].$m[2].'-'.(++$n).'.js';
                File::ensureDirectoryExists(dirname("{$outDir}/{$rel}"));
                File::put("{$outDir}/{$rel}", $r->body());
                $this->seen[$rel] = true;

                return '{{CRASH_ROOT}}'.$rel;
            }, $page);
    }

    /**
     * Fetch the paths (static host) not seen yet into the bundle.
     *
     * @param  list<string>  $paths
     * @return array<string, string> the fetched ones' bodies
     */
    private function download(array $paths, string $outDir): array
    {
        $todo = array_values(array_filter($paths, fn (string $p) => ! isset($this->seen[$p])));
        foreach ($todo as $p) {
            $this->seen[$p] = false;
        }
        if ($todo === []) {
            return [];
        }
        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn (string $p) => $pool->as($p)->withUserAgent('Mozilla/5.0')->timeout(120)
                ->retry(3, 1500, fn ($e) => ! $e instanceof RequestException || $e->response->serverError(), throw: false)
                ->get(self::HOST.str_replace('%2F', '/', rawurlencode($p))),
            $todo,
        ));
        $out = [];
        foreach ($todo as $p) {
            $r = $responses[$p] ?? null;
            if (! $r instanceof Response || ! $r->successful() || str_contains((string) $r->header('Content-Type'), 'text/html') && ! str_ends_with($p, '.html')) {
                continue;
            }
            File::ensureDirectoryExists(dirname("{$outDir}/{$p}"));
            File::put("{$outDir}/{$p}", $r->body());
            $this->seen[$p] = true;
            $this->fetched++;
            $out[$p] = $r->body();
            if ($this->progress) {
                ($this->progress)($p);
            }
        }

        return $out;
    }

    /**
     * The paths a fetched text file names, under `$root`.
     *
     * @return list<string>
     */
    private function refs(string $path, string $body, string $root): array
    {
        $dir = str_contains($path, '/') ? substr($path, 0, strrpos($path, '/') + 1) : '';
        $out = [];
        if (str_ends_with($path, '.css')) {
            preg_match_all('#url\(\s*[\'"]?([^\'")]+)[\'"]?\s*\)#i', $body, $u);
            foreach ($u[1] as $ref) {
                if (! preg_match('#^(data:|https?:|//|\#)#', $ref)) {
                    $out[] = self::normalize(str_starts_with($ref, '/') ? ltrim($ref, '/') : $dir.$ref);
                }
            }
        }
        foreach ($this->text($body) as $cand) {
            foreach ($this->resolve($cand, $dir, $root) as $p) {
                $out[] = $p;
            }
        }
        // webpack lazy chunks: "static/js/" + ({…}[e] || e) + "." + {3: "32deb225"}[e] + ".chunk.js"
        if (preg_match_all('#"([\w/.-]*)"\s*\+\s*\(\{[^{}]*\}\[\w\]\s*\|\|\s*\w\)\s*\+\s*"\."\s*\+\s*\{([^{}]*)\}\[\w\]\s*\+\s*"([\w.]+)"#', $body, $wp, PREG_SET_ORDER)) {
            foreach ($wp as $m) {
                preg_match_all('#(\d+)\s*:\s*"([0-9a-f]+)"#', $m[2], $ids, PREG_SET_ORDER);
                foreach ($ids as $id) {
                    $out[] = self::normalize($root.$m[1].$id[1].'.'.$id[2].$m[3]);
                }
            }
        }

        return array_values(array_unique(array_filter($out, fn (string $p) => str_starts_with($p, $root) && ! str_ends_with($p, '/'))));
    }

    /** @return list<string> the quoted strings in a text that look like asset paths */
    private function text(string $body): array
    {
        preg_match_all('#["\'`]((?:\.{0,2}/)?[\w@~+-][\w@~+./ -]{0,200}?\.(?:'.self::ASSET.'))(?:\?[^"\'`]*)?["\'`]#i', $body, $m);
        preg_match_all('#'.preg_quote(self::HOST, '#').'([\w@~+./-]+)#', $body, $h);

        return array_values(array_unique(array_merge($m[1], array_map(fn ($p) => '/'.$p, $h[1]))));
    }

    /**
     * Where a referenced path could be: from the host root (leading /), else
     * the referencing file's folder and each one above it up to `$root`.
     *
     * @return list<string>
     */
    private function resolve(string $ref, string $dir, string $root): array
    {
        if (str_contains($ref, '{') || str_contains($ref, ' ') && ! str_contains($ref, '/')) {
            return [];
        }
        if (str_starts_with($ref, '/')) {
            return [self::normalize(ltrim($ref, '/'))];
        }
        $out = [self::normalize($dir.$ref)];
        if (str_starts_with($ref, '.')) {
            return $out;
        }
        for ($d = $dir; str_starts_with($d, $root); $d = substr($d, 0, (int) strrpos(rtrim($d, '/'), '/') + 1)) {
            $out[] = self::normalize($d.$ref);
            if ($d === $root) {
                break;
            }
        }
        $out[] = self::normalize($root.$ref);

        return array_values(array_unique($out));
    }

    /** @return list<string> the static-host paths a client is known to load */
    public static function seeds(string $kind): array
    {
        $file = resource_path("crash/{$kind}-files.txt");

        return is_file($file) ? array_values(array_filter(array_map('trim', file($file) ?: []), fn (string $l) => $l !== '' && ! str_starts_with($l, '#'))) : [];
    }

    private static function normalize(string $path): string
    {
        $path = (string) preg_replace('#[?\#].*$#', '', $path);
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($parts);

                continue;
            }
            $parts[] = $seg;
        }

        return implode('/', $parts);
    }
}
