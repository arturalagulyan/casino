<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ImportsBetboyGames;
use App\Enums\BankType;
use App\Enums\ClientProtocol;
use App\Enums\Currency;
use App\Enums\GameEngine;
use App\Models\Category;
use App\Models\Game;
use App\Models\GameTemplate;
use App\Models\Tag;
use App\Services\GamePlay\BundleManager;
use App\Services\GamePlay\Nextgen\NextgenLibrary;
use App\Services\GamePlay\Nextgen\NextgenLiveClient;
use App\Services\GamePlay\Nextgen\NextgenMirror;
use App\Services\GamePlay\NetEnt\BetboySite;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Import an Aristocrat slot on NextGen\'s client from the Betboy lobby, the
 * way apollo:fetch imports Apollo ones:
 *
 *  1. launch it there as a DEMO session (fun money) and capture its setup
 *     (`init`: bets, paytable, lines) — and one round, the library's first
 *  2. mirror the client off the static host ({@see NextgenMirror}) to
 *     `storage/app/game-fetch/<Code>/`
 *  3. create/refresh the GameTemplate (client protocol Nextgen) and upload
 *     the files as its active bundle (entry: the launch page)
 *  4. record the outcome library — whole demo rounds (`nextgen:sample`) — up to --rounds
 *  5. create/refresh a Game in each shop, in the Aristocrat category
 *
 *   php artisan nextgen:fetch zorro
 *   php artisan nextgen:fetch --all
 */
class FetchNextgenGameCommand extends Command
{
    use ImportsBetboyGames;

    /** Aristocrat games Betboy serves on NextGen's GDM client (wrapper.html) */
    public const array GAMES = ['zorro', 'queen_of_the_nile_2_html', 'red_baron_html', 'choy_sun_doa_html'];


    protected $signature = 'nextgen:fetch
        {game? : Betboy game id or name (zorro, "Zorro")}
        {--all : Every Aristocrat game in the Betboy lobby on NextGen\'s client (wrapper.html)}
        {--code= : Template code (default: the name in StudlyCase, e.g. Zorro)}
        {--title= : Display title (default: the lobby\'s name)}
        {--shop=* : Shop id or name to add the game to (repeatable; default: every shop)}
        {--currency=EUR : Pricing currency of the stakes}
        {--rtp=90 : Per-shop RTP %}
        {--max-win=2000 : Per-shop max win (× bet)}
        {--category=* : Tag (by name, created if missing) for the game — the provider category is always "Aristocrat"}
        {--poster= : Poster image URL (default: the Betboy lobby tile)}
        {--rounds=3000 : Outcome library size to record up to}
        {--reuse-init : Take the setup and page captured by an earlier import instead of launching a demo (no Betboy launch)}
        {--betboy-token= : Betboy AuthByToken token (default: BETBOY_TOKEN)}';

    protected $description = 'Import an Aristocrat slot on NextGen\'s client from the Betboy lobby: mirror its client, capture its setup, record its outcome library';

    public function handle(BetboySite $betboy, NextgenMirror $mirror, BundleManager $bundles, NextgenLibrary $library): int
    {
        $betboy->withToken($this->option('betboy-token') ?: null);
        if ($this->shops() === null) {
            return self::FAILURE;
        }
        if ($this->option('all')) {
            $failed = [];
            foreach ($betboy->games() as $g) {
                if (! in_array($g['stringId'], self::GAMES, true)) {
                    continue;
                }
                $this->newLine();
                $this->info("━━ {$g['name']} ({$g['stringId']})");
                if ($this->import($betboy, $mirror, $bundles, $library, (string) $g['stringId']) !== self::SUCCESS) {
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

        return $this->import($betboy, $mirror, $bundles, $library, (string) $this->argument('game'));
    }

    private function import(BetboySite $betboy, NextgenMirror $mirror, BundleManager $bundles, NextgenLibrary $library, string $key): int
    {
        $shops = $this->shops() ?? [];

        // 1. the game and its setup, from a demo session
        try {
            $lobby = $betboy->game($key);
            $gameKey = (string) $lobby['stringId'];
            $earlier = GameTemplate::query()->where('client_protocol', ClientProtocol::Nextgen)->get()
                ->first(fn (GameTemplate $t) => ($t->bonus_config['nextgen']['game_key'] ?? null) === $gameKey);
            if ($this->option('reuse-init') && $earlier !== null && is_file($manifest = storage_path("app/game-fetch/{$earlier->code}/.nextgen-game.json"))) {
                $capture = $betboy->demo($gameKey)['page'];   // a fresh launch: a saved one has expired
                $cfg = (array) $earlier->bonus_config['nextgen'];
                [$init, $reelstrip, $game, $stake] = [(string) $cfg['init'], (string) $cfg['reelstrip'], (string) $cfg['game'], (int) $cfg['cost']];
                $this->line("  setup from template #{$earlier->id} {$earlier->code}");
            } else {
                $client = NextgenLiveClient::launch($betboy, $gameKey);   // Betboy only launches demos here
                $client->choices = NextgenSampleCommand::CHOICES[$gameKey] ?? null;
                $client->open();
                [$init, $reelstrip, $game, $stake] = [$client->initRaw, $client->reelstripRaw, $client->game, $client->stake()];
                NextgenSampleCommand::store($gameKey, $stake, $client->round());
                // the mirror's list is what a demo of it loads in a browser — a launch of its own
                $capture = $betboy->demo($gameKey)['page'];
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $setup = NextgenLiveClient::parse($init);
        $legal = array_map(fn ($b) => (int) $b * $stake, array_values(array_filter(explode('|', (string) ($setup['BD'] ?? '1')), 'strlen')));
        $this->info(sprintf('%s — NextGen %s: %d cents a round at 1, bets %s', $lobby['name'], $gameKey, $stake, $setup['BD'] ?? '?'));

        // 2. the client
        $multi = $this->option('all');
        $code = (string) (($multi ? null : $this->option('code')) ?: FetchNetEntGameCommand::codeFor((string) $lobby['name']));
        // codes compare case-insensitively: never take over another game's template
        $existing = GameTemplate::query()->where('code', $code)->first();
        if ($existing && ($existing->bonus_config['nextgen']['game_key'] ?? null) !== $gameKey) {
            $code .= 'Aristocrat';
            $existing = GameTemplate::query()->where('code', $code)->first();
            if ($existing && ($existing->bonus_config['nextgen']['game_key'] ?? null) !== $gameKey) {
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
            $m = $mirror->mirror($capture, $staging, fn (string $rel) => $this->output->write("\r  <fg=gray>·</> ".mb_strimwidth($rel, 0, 100).'   '));
            $this->newLine();
        } catch (RuntimeException $e) {
            File::deleteDirectory($staging);
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        File::put("{$staging}/.nextgen-game.json", (string) json_encode(['capture' => $capture, 'mirror' => $m]));   // for --reuse-init (left out of the bundle)
        File::deleteDirectory($dir);
        File::moveDirectory($staging, $dir);
        $this->table([], [
            ['files', "{$m['files']} ({$m['fetched']} downloaded)"],
            ['not on the host', $m['missing'] === [] ? 'none' : count($m['missing']).' (e.g. '.implode(', ', array_slice($m['missing'], 0, 3)).')'],
            ['mirrored to', $dir],
        ]);

        // 3. template — the maths is the outcome library
        $currency = Currency::tryFrom(strtoupper((string) $this->option('currency'))) ?? Currency::EUR;
        $options = array_map(fn (int $b) => round($b / 100, 2), $legal);
        $options = array_values(array_unique($options));
        sort($options);
        $template = GameTemplate::updateOrCreate(['code' => $code], array_filter([
            'title' => $title,
            'engine' => GameEngine::Internal,
            'device' => 'both',
            'bank_type' => BankType::Slots,
            'client_protocol' => ClientProtocol::Nextgen,
            'pricing_currency' => $currency,
            'default_denomination' => 1,
            'default_bet_options' => $options,
            'reel_count' => 5, 'row_count' => 3, 'min_match' => 3,
            'symbols' => [], 'symbol_count' => 0, 'paytable' => [], 'reel_strips' => [], 'paylines' => null,
            'has_free_spins' => true, 'has_gamble' => true,
            'bonus_config' => ['nextgen' => [
                'game_key' => $gameKey, 'name' => trim((string) $lobby['name']), 'game' => $game, 'cost' => $stake,
                'init' => $init, 'reelstrip' => $reelstrip, 'choices' => NextgenSampleCommand::CHOICES[$gameKey] ?? null,
            ]],
            'poster_path' => $this->poster($betboy, $lobby, $code),
            'is_active' => true,
        ], fn ($v) => $v !== null));
        $this->info(($template->wasRecentlyCreated ? 'Created' : 'Updated')." template #{$template->id} {$code} — {$title}");

        // 4. bundle
        $zip = $this->zip($dir, $code);
        $bundle = $bundles->store($template, new UploadedFile($zip, basename($zip), 'application/zip', null, true),
            entry: 'index.html', notes: Str::limit("NextGen client mirror (nextgen:fetch) of {$gameKey}", 250));
        File::delete($zip);
        $this->info("Bundle v{$bundle->version} active — {$bundle->file_count} files, entry {$bundle->entry}");

        // 5. the outcome library
        $stats = $library->stats($gameKey);
        $short = (int) $this->option('rounds') - $stats['rounds'];
        if ($short > 0) {   // empty, or an earlier import stopped part-way
            $this->line("  recording {$short} demo rounds for the outcome library…");
            $this->call('nextgen:sample', ['game' => $gameKey, '--rounds' => $short, '--betboy-token' => $this->option('betboy-token')]);
            $library->forget($gameKey);
            $stats = $library->stats($gameKey);
        }
        $this->info(sprintf('Outcome library: %d rounds (%d with features), return %.2f%%, top win %d× the bet',
            $stats['rounds'], $stats['features'], $stats['rtp'], intdiv($stats['max_win'], max(1, $stake))));

        // 6. games
        $category = Category::where('external_ref', 'betboy:aristocrat')->first()
            ?? Category::firstOrCreate(['slug' => 'aristocrat'], ['title' => 'Aristocrat', 'position' => 3]);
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
        if ($stats['rounds'] < (int) $this->option('rounds')) {   // the recorder stopped short: run again to fill it up
            $this->error("Outcome library short: {$stats['rounds']} of {$this->option('rounds')} rounds");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
