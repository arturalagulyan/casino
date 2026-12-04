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
use App\Services\GamePlay\Aristocrat\AristocratLibrary;
use App\Services\GamePlay\Aristocrat\AristocratLiveClient;
use App\Services\GamePlay\Aristocrat\AristocratMirror;
use App\Services\GamePlay\NetEnt\BetboySite;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Import a Aristocrat slot (*_html, *_at) from the Betboy lobby, the
 * way apollo:fetch imports Apollo ones:
 *
 *  1. launch it there as a DEMO session (fun money) and capture its setup
 *     (`init`: bets, paytable, lines) — and one round, the library's first
 *  2. mirror the client off the static host ({@see AristocratMirror}) to
 *     `storage/app/game-fetch/<Code>/`
 *  3. create/refresh the GameTemplate (client protocol Aristocrat) and upload
 *     the files as its active bundle (entry: the launch page)
 *  4. record the outcome library — whole demo rounds (`aristocrat:sample`) — up to --rounds
 *  5. create/refresh a Game in each shop, in the Aristocrat category
 *
 *   php artisan aristocrat:fetch werewolf_wild_html
 *   php artisan aristocrat:fetch --all
 */
class FetchAristocratGameCommand extends Command
{
    use ImportsBetboyGames;

    /** Aristocrat games Betboy serves on NextGen's clients (wrapper.html / wrapper2.html) — not this protocol */
    public const array NEXTGEN = ['zorro', 'wild_splash', 'pompeii', 'queen_of_the_nile_2_html', 'choy_sun_doa_html', 'red_baron_html'];

    protected $signature = 'aristocrat:fetch
        {game? : Betboy game id or name (werewolf_wild_html, "Werewolf Wild")}
        {--all : Every Aristocrat game in the Betboy lobby on these two clients (not the NextGen ones)}
        {--code= : Template code (default: the name in StudlyCase, e.g. WerewolfWild)}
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

    protected $description = 'Import an Aristocrat slot (*_html, *_at) from the Betboy lobby: mirror its client, capture its setup, record its outcome library';

    public function handle(BetboySite $betboy, AristocratMirror $mirror, BundleManager $bundles, AristocratLibrary $library): int
    {
        $betboy->withToken($this->option('betboy-token') ?: null);
        if ($this->shops() === null) {
            return self::FAILURE;
        }
        if ($this->option('all')) {
            $failed = [];
            foreach ($betboy->games() as $g) {
                // the NextGen-client games (wrapper.html / wrapper2.html) are another protocol
                if (($g['providerName'] ?? '') !== 'Aristocrat' || in_array($g['stringId'], self::NEXTGEN, true)) {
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

    private function import(BetboySite $betboy, AristocratMirror $mirror, BundleManager $bundles, AristocratLibrary $library, string $key): int
    {
        $shops = $this->shops() ?? [];

        // 1. the game and its setup, from a demo session
        try {
            $lobby = $betboy->game($key);
            $gameKey = (string) $lobby['stringId'];
            $earlier = GameTemplate::query()->where('client_protocol', ClientProtocol::Aristocrat)->get()
                ->first(fn (GameTemplate $t) => ($t->bonus_config['aristocrat']['game_key'] ?? null) === $gameKey);
            $cocos = AristocratLiveClient::cocos($gameKey);
            if ($this->option('reuse-init') && $earlier !== null && is_file($manifest = storage_path("app/game-fetch/{$earlier->code}/.aristocrat-game.json"))) {
                $html = (string) (json_decode((string) file_get_contents($manifest), true)['page'] ?? '');
                $init = (array) $earlier->bonus_config['aristocrat']['init'];
                $info = (array) ($earlier->bonus_config['aristocrat']['info'] ?? []);
                $cost = (int) ($earlier->bonus_config['aristocrat']['cost'] ?? 0);
                $this->line("  setup from template #{$earlier->id} {$earlier->code}");
            } else {
                $client = AristocratLiveClient::launch($betboy, $gameKey);   // Betboy only launches demos here
                $client->open();
                $html = $client->page;
                $init = $client->init;
                $info = $client->info;
                AristocratSampleCommand::store($gameKey, $round = $client->round());
                $cost = $round['cost'];
            }
            // the mirror's list is what a demo of it loads in a browser — a launch of its own
            $capture = $cocos ? $betboy->launchUrl($gameKey) : $betboy->demo($gameKey)['page'];
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $lines = max(1, (int) ($init['betInfo']['lines'] ?? 1));
        $settings = (array) ($init['betSettings'] ?? []);
        $settings = isset($settings['bets']) ? $settings : (array) (reset($settings) ?: []);   // *_at: per currency
        $bets = array_values(array_map('intval', (array) (isset($settings['multiple']) ? ($settings['multiple'][0] ?? [1]) : ($settings['bets'] ?? [1]))));
        $this->info(sprintf('%s — Aristocrat %s: %d lines, bets %s', $lobby['name'], $gameKey, $lines, implode(',', $bets)));

        // 2. the client
        $multi = $this->option('all');
        $code = (string) (($multi ? null : $this->option('code')) ?: FetchNetEntGameCommand::codeFor((string) $lobby['name']));
        // codes compare case-insensitively: never take over another game's template
        $existing = GameTemplate::query()->where('code', $code)->first();
        if ($existing && ($existing->bonus_config['aristocrat']['game_key'] ?? null) !== $gameKey) {
            $code .= 'Aristocrat';
            $existing = GameTemplate::query()->where('code', $code)->first();
            if ($existing && ($existing->bonus_config['aristocrat']['game_key'] ?? null) !== $gameKey) {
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
            $m = $mirror->mirror($capture, $html, $cocos, $staging, fn (string $rel) => $this->output->write("\r  <fg=gray>·</> ".mb_strimwidth($rel, 0, 100).'   '));
            $this->newLine();
        } catch (RuntimeException $e) {
            File::deleteDirectory($staging);
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        File::put("{$staging}/.aristocrat-game.json", (string) json_encode(['page' => $html, 'mirror' => $m]));   // for --reuse-init (left out of the bundle)
        File::deleteDirectory($dir);
        File::moveDirectory($staging, $dir);
        $this->table([], [
            ['files', "{$m['files']} ({$m['fetched']} downloaded)"],
            ['not on the host', $m['missing'] === [] ? 'none' : count($m['missing']).' (e.g. '.implode(', ', array_slice($m['missing'], 0, 3)).')'],
            ['mirrored to', $dir],
        ]);

        // 3. template — the maths is the outcome library
        $currency = Currency::tryFrom(strtoupper((string) $this->option('currency'))) ?? Currency::EUR;
        $options = array_map(fn (int $b) => round($b * $cost / 100, 2), $bets);
        $options = array_values(array_unique($options));
        sort($options);
        $template = GameTemplate::updateOrCreate(['code' => $code], array_filter([
            'title' => $title,
            'engine' => GameEngine::Internal,
            'device' => 'both',
            'bank_type' => BankType::Slots,
            'client_protocol' => ClientProtocol::Aristocrat,
            'pricing_currency' => $currency,
            'default_denomination' => 1,
            'default_bet_options' => $options,
            'reel_count' => 5, 'row_count' => 3, 'min_match' => 3,
            'symbols' => [], 'symbol_count' => 0, 'paytable' => [], 'reel_strips' => [], 'paylines' => null,
            'has_free_spins' => true, 'has_gamble' => true,
            'bonus_config' => ['aristocrat' => [
                'game_key' => $gameKey, 'name' => trim((string) $lobby['name']), 'cocos' => $cocos,
                'lines' => $lines, 'cost' => $cost, 'bets' => $bets, 'init' => $init, 'info' => $info,
            ]],
            'poster_path' => $this->poster($betboy, $lobby, $code),
            'is_active' => true,
        ], fn ($v) => $v !== null));
        $this->info(($template->wasRecentlyCreated ? 'Created' : 'Updated')." template #{$template->id} {$code} — {$title}");

        // 4. bundle
        $zip = $this->zip($dir, $code);
        $bundle = $bundles->store($template, new UploadedFile($zip, basename($zip), 'application/zip', null, true),
            entry: 'index.html', notes: Str::limit("Aristocrat client mirror (aristocrat:fetch) of {$gameKey}", 250));
        File::delete($zip);
        $this->info("Bundle v{$bundle->version} active — {$bundle->file_count} files, entry {$bundle->entry}");

        // 5. the outcome library
        $stats = $library->stats($gameKey);
        $short = (int) $this->option('rounds') - $stats['rounds'];
        if ($short > 0) {   // empty, or an earlier import stopped part-way
            $this->line("  recording {$short} demo rounds for the outcome library…");
            $this->call('aristocrat:sample', ['game' => $gameKey, '--rounds' => $short, '--betboy-token' => $this->option('betboy-token')]);
            $library->forget($gameKey);
            $stats = $library->stats($gameKey);
        }
        $this->info(sprintf('Outcome library: %d rounds (%d with features), return %.2f%%, top win %d× the bet',
            $stats['rounds'], $stats['features'], $stats['rtp'], intdiv($stats['max_win'], max(1, $cost))));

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
