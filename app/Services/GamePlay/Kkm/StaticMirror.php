<?php

namespace App\Services\GamePlay\Kkm;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * What the Kajot / Konami / Mascot mirrors share: downloading a set of files
 * off a static host into a bundle directory, and digging the asset paths out
 * of a client's scripts and stylesheets.
 */
abstract class StaticMirror
{
    private const int CONCURRENCY = 12;

    protected int $fetched = 0;

    /** @var list<string> */
    protected array $missing = [];

    /** @var list<string> neither fetched nor refused (a timeout, a server error): there may be such a file */
    protected array $unanswered = [];

    /** @var array<string, true> files already written (bundle-relative) */
    protected array $written = [];

    /** @var (callable(string): void)|null */
    protected $progress;

    protected function reset(string $outDir, ?callable $progress): void
    {
        $this->progress = $progress;
        $this->fetched = 0;
        $this->missing = [];
        $this->unanswered = [];
        $this->written = [];
        File::deleteDirectory($outDir);
        File::ensureDirectoryExists($outDir);
    }

    /**
     * Download `$rels` (relative to `$base`) into `$dir` under `$prefix` + the
     * same relative path; a miss is fatal when `$required`. Files already
     * written are skipped.
     *
     * @param  list<string>  $rels
     * @return array<string, string> rel => body, of the ones fetched now
     */
    protected function fetch(string $base, array $rels, string $dir, bool $required, string $prefix = ''): array
    {
        $bodies = [];
        $rels = array_values(array_unique(array_filter($rels, fn (string $r) => $r !== '' && ! str_contains($r, '..') && ! isset($this->written[$prefix.$r]))));
        foreach (array_chunk($rels, self::CONCURRENCY) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $rel) => $pool->as($rel)->withUserAgent('Mozilla/5.0')->timeout(120)
                    ->retry(3, 1000, fn ($e) => ! $e instanceof RequestException || $e->response->serverError(), throw: false)
                    ->get($base.self::encode($rel)),
                $chunk,
            ));
            foreach ($chunk as $rel) {
                $r = $responses[$rel] ?? null;
                if (! $r instanceof Response || $r->serverError()) {   // busy: once more, alone
                    $r = rescue(fn () => Http::withUserAgent('Mozilla/5.0')->timeout(120)->retry(3, 3000, throw: false)->get($base.self::encode($rel)), null, false);
                }
                if (! $r instanceof Response || ! $r->successful()) {
                    if ($required) {
                        throw new RuntimeException("{$base}{$rel}: ".($r instanceof Response ? 'HTTP '.$r->status() : 'no response'));
                    }
                    $this->missing[] = $prefix.$rel;
                    if (! $r instanceof Response || $r->serverError()) {
                        $this->unanswered[] = $prefix.$rel;
                    }

                    continue;
                }
                File::ensureDirectoryExists(dirname("{$dir}/{$prefix}{$rel}"));
                File::put("{$dir}/{$prefix}{$rel}", $r->body());
                $this->written[$prefix.$rel] = true;
                $bodies[$rel] = $r->body();
                $this->fetched++;
                if ($this->progress) {
                    ($this->progress)($prefix.$rel);
                }
            }
        }

        return $bodies;
    }

    /** A relative path, its segments URL-encoded (folders with spaces). */
    protected static function encode(string $rel): string
    {
        return implode('/', array_map(fn (string $s) => rawurlencode(rawurldecode($s)), explode('/', $rel)));
    }

    /**
     * `url(…)` references of a stylesheet at `$at` (bundle-relative), resolved
     * against it; data: URIs and absolute URLs left out.
     *
     * @return list<string>
     */
    protected static function cssUrls(string $css, string $at): array
    {
        preg_match_all('#url\(\s*[\'"]?([^\'")]+?)[\'"]?\s*\)#i', $css, $m);
        $dir = str_contains($at, '/') ? dirname($at).'/' : '';
        $out = [];
        foreach ($m[1] as $u) {
            $u = (string) preg_replace('/[?#].*$/', '', trim($u));
            if ($u === '' || preg_match('#^(data:|https?:|//)#i', $u)) {
                continue;
            }
            $out[] = self::normalize($u[0] === '/' ? ltrim($u, '/') : $dir.$u);
        }

        return array_values(array_unique($out));
    }

    /** `a/b/../c/./d` → `a/c/d`. */
    protected static function normalize(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $seg) {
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

    /** Not a bundle to serve while the host left files unanswered. */
    protected function assertAnswered(): void
    {
        if ($this->unanswered !== []) {
            throw new RuntimeException(count($this->unanswered).' files without an answer, e.g. '.implode(', ', array_slice($this->unanswered, 0, 3)).' — try again');
        }
    }

    /** @return array{files: int, fetched: int, missing: list<string>} */
    protected function summary(): array
    {
        return ['files' => count($this->written) + 1, 'fetched' => $this->fetched, 'missing' => array_values(array_unique($this->missing))];
    }
}
