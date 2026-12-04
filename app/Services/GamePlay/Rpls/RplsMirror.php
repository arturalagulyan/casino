<?php

namespace App\Services\GamePlay\Rpls;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Mirrors an Aristocrat game on the rpls client (ah/wrapper2.html: Pompeii, Wild
 * Splash) off Betboy's static host. It loads its files from code, so the list is
 * what the page loads in headless Chromium (resources/aristocrat/capture.cjs —
 * the engine preloads everything). The bundle keeps the host's layout:
 *
 *   index.html     wrapper2.html, its <base> named {{RP_ROOT}}ah/ and its query string
 *                  (server = ours) {{RP_QUERY}} — play() fills them in
 *   ah/…           static/loader, <game>/_js, <game>/aristocrat/…
 */
class RplsMirror
{
    public const string HOST = 'https://static.joker-entry.link/';

    private const int CONCURRENCY = 12;

    private int $fetched = 0;

    /** @var list<string> */
    private array $missing = [];

    /** @var (callable(string): void)|null */
    private $progress;

    /**
     * @param  string  $launch  a fresh demo launch of the game (Betboy's page URL), for the capture
     * @return array{game: string, files: int, fetched: int, missing: list<string>}
     */
    public function mirror(string $launch, string $outDir, ?callable $progress = null): array
    {
        $outDir = rtrim($outDir, '/');
        $this->progress = $progress;
        $this->fetched = 0;
        $this->missing = [];
        File::deleteDirectory($outDir);
        File::ensureDirectoryExists($outDir);
        if (! preg_match('#^'.preg_quote(self::HOST, '#').'ah/wrapper2\.html\?#', $launch)) {
            throw new RuntimeException("Not an rpls launch page: {$launch}");
        }
        parse_str((string) parse_url($launch, PHP_URL_QUERY), $q);
        $game = (string) ($q['game'] ?? '');

        // 1. what the page loads off the static host
        $captured = $this->capture($launch);
        $rels = [];
        foreach ($captured['requests'] as $r) {
            $u = (string) ($r['url'] ?? '');
            if (str_starts_with($u, self::HOST.'ah/') && ($r['method'] ?? 'GET') === 'GET' && ! isset($r['failed']) && (int) ($r['status'] ?? 0) < 400) {
                $rels[ltrim(rawurldecode((string) parse_url(substr($u, strlen(self::HOST) - 1), PHP_URL_PATH)), '/')] = true;
            }
        }
        $rels = array_keys(array_filter($rels, fn ($v, string $k) => ! str_contains($k, '..') && ! str_ends_with($k, '/'), ARRAY_FILTER_USE_BOTH));
        if (count($rels) < 20) {
            throw new RuntimeException("{$game}: only ".count($rels).' static files loaded — '.implode('; ', array_slice($captured['errors'], 0, 2)));
        }
        $this->fetch($rels, $outDir);
        if (! is_file("{$outDir}/ah/wrapper2.html")) {
            throw new RuntimeException("{$game}: no wrapper2.html");
        }

        // 2. the page: its <base>, and the query string its scripts read, for play() to fill in
        $html = (string) file_get_contents("{$outDir}/ah/wrapper2.html");
        $page = (string) preg_replace('#<head([^>]*)>#i', '<head$1><base href="{{RP_ROOT}}ah/">'
            .'<script>history.replaceState(null,"",location.pathname+"?{{RP_QUERY}}");</script>', $html, 1, $n);
        if ($n !== 1) {
            throw new RuntimeException("{$game}: no <head> in wrapper2.html");
        }
        File::put("{$outDir}/index.html", $page);

        return ['game' => $game, 'files' => count(File::allFiles($outDir)), 'fetched' => $this->fetched, 'missing' => array_values(array_unique($this->missing))];
    }

    /** @return array{requests: list<array<string, mixed>>, errors: list<string>} */
    private function capture(string $launch): array
    {
        $out = storage_path('app/tmp/rpls-capture-'.getmypid().'.json');
        File::ensureDirectoryExists(dirname($out));
        $result = Process::timeout(600)
            ->env(['ARISTOCRAT_PLAYWRIGHT' => (string) config('services.microgaming.playwright', '/opt/pw/node_modules')])
            ->run(['node', resource_path('aristocrat/capture.cjs'), $launch, $out]);
        if (! is_file($out)) {
            throw new RuntimeException('rpls capture failed: '.mb_strimwidth($result->errorOutput(), 0, 300));
        }
        $data = (array) json_decode((string) file_get_contents($out), true);
        File::delete([$out, str_replace('.json', '.png', $out)]);

        return ['requests' => (array) ($data['requests'] ?? []), 'errors' => (array) ($data['errors'] ?? [])];
    }

    /** @param list<string> $rels */
    private function fetch(array $rels, string $dir): void
    {
        foreach (array_chunk($rels, self::CONCURRENCY) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $rel) => $pool->as($rel)->withUserAgent('Mozilla/5.0')->timeout(120)
                    ->retry(3, 1000, fn ($e) => ! $e instanceof RequestException || $e->response->serverError(), throw: false)
                    ->get(self::HOST.implode('/', array_map('rawurlencode', explode('/', $rel)))),
                $chunk,
            ));
            foreach ($chunk as $rel) {
                $r = $responses[$rel] ?? null;
                if (! $r instanceof \Illuminate\Http\Client\Response || ! $r->successful()) {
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
