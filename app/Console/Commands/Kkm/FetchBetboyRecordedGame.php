<?php

namespace App\Console\Commands\Kkm;

use App\Console\Commands\Concerns\ImportsBetboyGames;
use App\Console\Commands\FetchNetEntGameCommand;
use App\Enums\BankType;
use App\Enums\ClientProtocol;
use App\Enums\Currency;
use App\Enums\GameEngine;
use App\Models\Category;
use App\Models\Game;
use App\Models\GameTemplate;
use App\Models\Tag;
use App\Services\GamePlay\BundleManager;
use App\Services\GamePlay\Kkm\RoundLibrary;
use App\Services\GamePlay\NetEnt\BetboySite;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Import a Betboy game the way apollo:fetch / igrosoft:fetch do, for the
 * Kajot / Konami / Mascot families (one subclass each):
 *
 *  1. launch it there as a DEMO session (fun credits) and capture its setup
 *     — and one round, the library's first
 *  2. mirror the client off the static host to `storage/app/game-fetch/<Code>/`
 *  3. create/refresh the GameTemplate and upload the files as its active bundle
 *  4. record the outcome library (`<prefix>:sample`) up to --rounds
 *  5. create/refresh a Game in each shop, in the provider's category
 */
abstract class FetchBetboyRecordedGame extends Command
{
    use ImportsBetboyGames;

    /** Provider name in Betboy's lobby, e.g. "Kajot". */
    abstract protected function provider(): string;

    /** Whether a lobby game (of this provider) is one this command imports. */
    protected function handles(array $lobby): bool
    {
        return true;
    }

    abstract protected function protocol(): ClientProtocol;

    /** bonus_config key and command prefix, e.g. "kajot". */
    abstract protected function key(): string;

    abstract protected function library(): RoundLibrary;

    /**
     * A demo launch: Betboy's page, the setup to keep in bonus_config, and a
     * first round stored (or not).
     *
     * @return array{page: string, config: array<string, mixed>}
     */
    abstract protected function capture(BetboySite $betboy, string $gameKey): array;

    /**
     * The client mirrored into `$dir`; `config` (optional) is kept in bonus_config besides the capture's.
     *
     * @return array{game: string, title: string, files: int, fetched: int, missing: list<string>, config?: array<string, mixed>}
     */
    abstract protected function mirror(string $page, string $dir, callable $progress, array $config = []): array;

    /**
     * The template's bet options (money) and a line for the console.
     *
     * @param  array<string, mixed>  $config
     * @return array{0: list<float>, 1: string}
     */
    abstract protected function bets(array $config): array;

    /**
     * Library units a recorded round's win is counted in, per unit of the stake
     * it was recorded at — the console's "top win × the bet".
     *
     * @param  array<string, mixed>  $config
     */
    protected function stakeUnits(array $config): int
    {
        return max(1, (int) ($config['stake'] ?? 1));
    }

    /** Library modes to fill besides the plain spin ('' ), e.g. bought features. @param array<string, mixed> $config @return list<string> */
    protected function modes(array $config): array
    {
        return [''];
    }

    /** Rounds a bought feature's library is filled to, of the plain spin's `$rounds`. */
    protected function modeRounds(int $rounds): int
    {
        return (int) ceil($rounds / 3);
    }

    /** The lobby category the games go in (its external_ref). */
    protected function categoryRef(): string
    {
        return 'betboy:'.Str::slug($this->provider());
    }

    /** Rounds the bought feature `$mode`'s library is filled to (by default modeRounds()). @param array<string, mixed> $config */
    protected function modeTarget(string $mode, array $config, int $rounds): int
    {
        return $this->modeRounds($rounds);
    }

    /** After the outcome library: anything else the protocol draws on. */
    protected function afterLibrary(string $gameKey, array $config): void {}

    public function handle(BetboySite $betboy, BundleManager $bundles): int
    {
        $betboy->withToken($this->option('betboy-token') ?: null);
        if ($this->shops() === null) {
            return self::FAILURE;
        }
        if ($this->option('all')) {
            $failed = [];
            foreach ($betboy->games() as $g) {
                if (($g['providerName'] ?? '') !== $this->provider() || ! $this->handles($g)) {
                    continue;
                }
                $this->newLine();
                $this->info("━━ {$g['name']} ({$g['stringId']})");
                try {
                    $ok = $this->import($betboy, $bundles, (string) $g['stringId']);
                } catch (\Throwable $e) {
                    $this->error($e->getMessage());
                    $ok = self::FAILURE;
                }
                if ($ok !== self::SUCCESS) {
                    $failed[] = $g['stringId'];
                }
            }
            if ($failed !== []) {
                $this->error('Failed: '.implode(', ', $failed));
            }

            return $failed === [] ? self::SUCCESS : self::FAILURE;
        }
        if (! $this->argument('game')) {
            $this->error('Name a game, or pass --all.');

            return self::FAILURE;
        }

        return $this->import($betboy, $bundles, (string) $this->argument('game'));
    }

    private function import(BetboySite $betboy, BundleManager $bundles, string $key): int
    {
        $shops = $this->shops() ?? [];
        $k = $this->key();

        // 1. the game and its setup, from a demo session
        try {
            $lobby = $betboy->game($key);
            $gameKey = (string) $lobby['stringId'];
            $earlier = GameTemplate::query()->where('client_protocol', $this->protocol())->get()
                ->first(fn (GameTemplate $t) => ($t->bonus_config[$k]['game_key'] ?? null) === $gameKey);
            if ($this->option('reuse-init') && $earlier !== null && is_file($manifest = storage_path("app/game-fetch/{$earlier->code}/.{$k}-game.json"))) {
                $page = (string) (json_decode((string) file_get_contents($manifest), true)['page'] ?? '');
                $config = (array) $earlier->bonus_config[$k];
                $this->line("  setup from template #{$earlier->id} {$earlier->code}");
            } else {
                ['page' => $page, 'config' => $config] = $this->capture($betboy, $gameKey);
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $config = ['game_key' => $gameKey, 'name' => trim((string) $lobby['name'])] + $config;
        [$options, $describe] = $this->bets($config);
        $this->info("{$lobby['name']} — {$this->provider()} {$gameKey}: {$describe}");

        // 2. the client
        $multi = $this->option('all');
        $code = (string) (($multi ? null : $this->option('code')) ?: FetchNetEntGameCommand::codeFor((string) $lobby['name']));
        // codes compare case-insensitively: never take over another game's template
        $existing = GameTemplate::query()->where('code', $code)->first();
        if ($existing && ($existing->bonus_config[$k]['game_key'] ?? null) !== $gameKey) {
            $code .= Str::studly($k);
            $existing = GameTemplate::query()->where('code', $code)->first();
            if ($existing && ($existing->bonus_config[$k]['game_key'] ?? null) !== $gameKey) {
                $this->error("Template code {$code} is taken by #{$existing->id} {$existing->code} ({$existing->title}) — pass another --code.");

                return self::FAILURE;
            }
            $this->warn("  code taken by another game — using {$code}");
        }
        $title = (string) (($multi ? null : $this->option('title')) ?: trim((string) $lobby['name']));
        $dir = storage_path("app/game-fetch/{$code}");
        $staging = storage_path('app/game-fetch/_incoming-'.getmypid());
        $this->info('Mirroring the client…');
        try {
            $m = $this->mirror($page, $staging, fn (string $rel) => $this->output->write("\r  <fg=gray>·</> ".mb_strimwidth($rel, 0, 100).'   '), $config);
            $this->newLine();
        } catch (RuntimeException $e) {
            File::deleteDirectory($staging);
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        File::put("{$staging}/.{$k}-game.json", (string) json_encode(['page' => $page, 'mirror' => $m]));   // for --reuse-init (left out of the bundle)
        File::deleteDirectory($dir);
        File::moveDirectory($staging, $dir);
        $this->table([], [
            ['files', "{$m['files']} ({$m['fetched']} downloaded)"],
            ['not on the host', $m['missing'] === [] ? 'none' : count($m['missing']).' (e.g. '.implode(', ', array_slice($m['missing'], 0, 3)).')'],
            ['mirrored to', $dir],
        ]);

        // 3. template — the maths is the outcome library
        $currency = Currency::tryFrom(strtoupper((string) $this->option('currency'))) ?? Currency::EUR;
        $template = GameTemplate::updateOrCreate(['code' => $code], array_filter([
            'title' => $title,
            'engine' => GameEngine::Internal,
            'device' => 'both',
            'bank_type' => BankType::Slots,
            'client_protocol' => $this->protocol(),
            'pricing_currency' => $currency,
            'default_denomination' => 1,
            'default_bet_options' => $options,
            'reel_count' => 5, 'row_count' => 3, 'min_match' => 3,
            'symbols' => [], 'symbol_count' => 0, 'paytable' => [], 'reel_strips' => [], 'paylines' => null,
            'has_free_spins' => true, 'has_gamble' => (bool) ($config['gamble'] ?? false),
            'bonus_config' => [$k => $config + ['game' => $m['game']] + (array) ($m['config'] ?? [])],
            'poster_path' => $this->poster($betboy, $lobby, $code),
            'is_active' => true,
        ], fn ($v) => $v !== null));
        $this->info(($template->wasRecentlyCreated ? 'Created' : 'Updated')." template #{$template->id} {$code} — {$title}");

        // 4. bundle
        $zip = $this->zip($dir, $code);
        $bundle = $bundles->store($template, new UploadedFile($zip, basename($zip), 'application/zip', null, true),
            entry: 'index.html', notes: Str::limit("{$this->provider()} client mirror ({$k}:fetch) of {$gameKey}", 250));
        File::delete($zip);
        $this->info("Bundle v{$bundle->version} active — {$bundle->file_count} files, entry {$bundle->entry}");

        // 5. the outcome library
        $short = false;
        foreach ($this->modes($config) as $mode) {
            $library = $this->library();
            $stats = $library->stats($gameKey, $mode);
            $want = (int) $this->option('rounds');
            if ($mode !== '') {
                $want = $this->modeTarget($mode, $config, $want);
            }
            $missing = $want - $stats['rounds'];
            if ($missing > 0) {   // empty, or an earlier import stopped part-way
                $this->line("  recording {$missing} demo rounds".($mode !== '' ? " ({$mode})" : '').' for the outcome library…');
                $this->call(str_replace('_', '-', $k).':sample', array_filter(['game' => $gameKey, '--rounds' => $missing, '--mode' => $mode ?: null,
                    '--betboy-token' => $this->option('betboy-token')], fn ($v) => $v !== null));
                $library->forget($gameKey, $mode);
                $stats = $library->stats($gameKey, $mode);
            }
            $this->info(sprintf('Outcome library%s: %d rounds (%d with features), return %.2f%%, top win %d× the bet',
                $mode !== '' ? " ({$mode})" : '', $stats['rounds'], $stats['features'], $stats['rtp'],
                intdiv($stats['max_win'], $this->stakeUnits($config) * ($mode !== '' ? max(1, (int) ($config['modes'][$mode] ?? 1)) : 1))));
            $short = $short || $stats['rounds'] < $want;
        }

        $this->afterLibrary($gameKey, (array) $template->bonus_config[$k]);

        // 6. games
        $category = Category::where('external_ref', $this->categoryRef())->first()
            ?? Category::firstOrCreate(['slug' => Str::slug($this->provider())], ['title' => $this->provider(), 'position' => 3]);
        foreach ((array) $this->option('category') as $name) {
            $template->tags()->syncWithoutDetaching([Tag::firstOrCreate(['slug' => Str::slug((string) $name)], ['name' => (string) $name, 'position' => 10])->id]);
        }
        foreach ($shops as $shop) {
            $row = Game::updateOrCreate(['shop_id' => $shop->id, 'template_id' => $template->id], [
                'title' => $title, 'bank_type' => BankType::Slots, 'rtp_percent' => (int) $this->option('rtp'),
                'max_win_multiplier' => (int) $this->option('max-win'), 'reserve_percent' => 4,
                'bet_options' => $options, 'denomination' => 1, 'pricing_currency' => $currency, 'is_visible' => true,
            ]);
            $row->categories()->syncWithoutDetaching([$category->id]);
            $this->line("  <fg=green>✓</> game #{$row->id} in shop {$shop->name}");
        }

        $this->newLine();
        $this->info('Done. Try it: '.url("/games/demo/{$code}"));
        if ($short) {   // the recorder stopped short: run again to fill it up
            $this->error('Outcome library short of '.$this->option('rounds').' rounds');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** The options every importer takes, for its $signature. */
    protected static function commonOptions(): string
    {
        return '
        {--all : Every game of the provider in the Betboy lobby}
        {--code= : Template code (default: the name in StudlyCase)}
        {--title= : Display title (default: the lobby\'s name)}
        {--shop=* : Shop id or name to add the game to (repeatable; default: every shop)}
        {--currency=EUR : Pricing currency of the stakes}
        {--rtp=90 : Per-shop RTP %}
        {--max-win=2000 : Per-shop max win (× bet)}
        {--category=* : Tag (by name, created if missing) for the game — the provider category is always set}
        {--poster= : Poster image URL (default: the Betboy lobby tile)}
        {--rounds=3000 : Outcome library size to record up to}
        {--reuse-init : Take the setup and page captured by an earlier import instead of launching a demo (no Betboy launch)}
        {--betboy-token= : Betboy AuthByToken token (default: BETBOY_TOKEN)}';
    }
}
