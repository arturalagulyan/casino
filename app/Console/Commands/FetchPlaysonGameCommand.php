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
use App\Services\GamePlay\NetEnt\BetboySite;
use App\Services\GamePlay\Playson\PlaysonLibrary;
use App\Services\GamePlay\Playson\PlaysonMirror;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Import a Playson slot from the Betboy lobby, the way apollo:fetch imports
 * Apollo ones:
 *
 *  1. launch it there as a DEMO session (fun credits) and capture its setup
 *     (connect / reconnect: stakes, paytable, reels) and its total-bet
 *     multiplier (one spin — kept as the library's first round)
 *  2. mirror the client off the static host ({@see PlaysonMirror}) — the
 *     game's own files to `storage/app/game-fetch/<Code>/`, the platform's
 *     resources every game shares to `storage/app/game-shared/playson/`
 *  3. create/refresh the GameTemplate (client protocol Playson) and upload
 *     the files as its active bundle (entry: the launch page)
 *  4. record the outcome library — whole demo rounds (`playson:sample`) — up to --rounds
 *  5. create/refresh a Game in each shop, in the Playson category
 *
 *   php artisan playson:fetch burning_wins_ps_html
 *   php artisan playson:fetch --all
 */
class FetchPlaysonGameCommand extends Command
{
    use ImportsBetboyGames;

    protected $signature = 'playson:fetch
        {game? : Betboy game id or name (burning_wins_ps_html, "Burning Wins")}
        {--all : Every Playson game in the Betboy lobby}
        {--code= : Template code (default: the name in StudlyCase, e.g. BurningWins)}
        {--title= : Display title (default: the lobby\'s name)}
        {--shop=* : Shop id or name to add the game to (repeatable; default: every shop)}
        {--currency=EUR : Pricing currency of the stakes}
        {--rtp=90 : Per-shop RTP %}
        {--max-win=2000 : Per-shop max win (× bet)}
        {--category=* : Tag (by name, created if missing) for the game — the provider category is always "Playson"}
        {--poster= : Poster image URL (default: the Betboy lobby tile)}
        {--rounds=3000 : Outcome library size to record up to}
        {--reuse-init : Take the setup and page captured by an earlier import instead of launching a demo (no Betboy launch)}
        {--betboy-token= : Betboy AuthByToken token (default: BETBOY_TOKEN)}';

    protected $description = 'Import a Playson slot from the Betboy lobby: mirror its client, capture its setup, record its outcome library';

    public function handle(BetboySite $betboy, PlaysonMirror $mirror, BundleManager $bundles, PlaysonLibrary $library): int
    {
        $betboy->withToken($this->option('betboy-token') ?: null);
        if ($this->shops() === null) {
            return self::FAILURE;
        }
        if ($this->option('all')) {
            $failed = [];
            foreach ($betboy->games() as $g) {
                if (($g['providerName'] ?? '') !== 'Playson') {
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

    private function import(BetboySite $betboy, PlaysonMirror $mirror, BundleManager $bundles, PlaysonLibrary $library, string $key): int
    {
        $shops = $this->shops() ?? [];

        // 1. the game, its setup and its total-bet multiplier, from a demo session
        try {
            $lobby = $betboy->game($key);
            $gameKey = (string) $lobby['stringId'];
            $earlier = GameTemplate::query()->where('client_protocol', ClientProtocol::Playson)->get()
                ->first(fn (GameTemplate $t) => ($t->bonus_config['playson']['game_key'] ?? null) === $gameKey);
            if ($this->option('reuse-init') && $earlier !== null && is_file($manifest = storage_path("app/game-fetch/{$earlier->code}/.playson-game.json"))) {
                $ps = (array) $earlier->bonus_config['playson'];
                [$html, $connect, $reconnect, $mult, $coins] = [(string) (json_decode((string) file_get_contents($manifest), true)['page'] ?? ''), (string) $ps['connect'], (string) $ps['reconnect'], (int) $ps['mult'], (array) $ps['coins']];
                $this->line("  setup from template #{$earlier->id} {$earlier->code}");
            } else {
                $client = PlaysonSampleCommand::launch($betboy, $gameKey);   // refuses anything but a demo player
                $html = $client->page;
                PlaysonSampleCommand::store($gameKey, $client, $client->round($client->stakes[0]));
                $client->close();
                [$connect, $reconnect, $mult, $coins] = [$client->connect, $client->reconnect, $client->mult, $client->stakes];
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $choice = preg_match('/freegame_possible_symbols=|client_response_start_val=/', $reconnect) === 1;
        $this->info(sprintf('%s — Playson %s: bet = coin × %d, coins %s', $lobby['name'], $gameKey, $mult, implode(',', $coins)));

        // 2. the client
        $multi = $this->option('all');
        $code = (string) (($multi ? null : $this->option('code')) ?: FetchNetEntGameCommand::codeFor((string) $lobby['name']));
        // codes compare case-insensitively: never take over another game's template
        $existing = GameTemplate::query()->where('code', $code)->first();
        if ($existing && ($existing->bonus_config['playson']['game_key'] ?? null) !== $gameKey) {
            $code .= 'Playson';
            $existing = GameTemplate::query()->where('code', $code)->first();
            if ($existing && ($existing->bonus_config['playson']['game_key'] ?? null) !== $gameKey) {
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
            $m = $mirror->mirror($html, $staging, fn (string $rel) => $this->output->write("\r  <fg=gray>·</> ".mb_strimwidth($rel, 0, 100).'   '));
            $this->newLine();
        } catch (RuntimeException $e) {
            File::deleteDirectory($staging);
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        File::put("{$staging}/.playson-game.json", (string) json_encode(['page' => $html, 'mirror' => $m]));   // for --reuse-init (left out of the bundle)
        File::deleteDirectory($dir);
        File::moveDirectory($staging, $dir);
        $this->table([], [
            ['game files', "{$m['files']} ({$m['fetched']} downloaded, {$m['reused']} already there)"],
            ['shared files', (string) $m['shared']],
            ['not on the host', $m['missing'] === [] ? 'none' : count($m['missing']).' (e.g. '.implode(', ', array_slice($m['missing'], 0, 3)).')'],
            ['mirrored to', $dir],
        ]);

        // 3. template — the maths is the outcome library
        $currency = Currency::tryFrom(strtoupper((string) $this->option('currency'))) ?? Currency::EUR;
        $options = array_map(fn (int $c) => round($c * $mult / 100, 2), $coins);
        $reels = preg_match_all('/<reel id="\d+"/', (string) (preg_match('#<reels id="1">(.*?)</reels>#s', $reconnect, $r) ? $r[1] : ''));
        $template = GameTemplate::updateOrCreate(['code' => $code], array_filter([
            'title' => $title,
            'engine' => GameEngine::Internal,
            'device' => 'both',
            'bank_type' => BankType::Slots,
            'client_protocol' => ClientProtocol::Playson,
            'pricing_currency' => $currency,
            'default_denomination' => 1,
            'default_bet_options' => $options,
            'reel_count' => $reels ?: 5, 'row_count' => 3, 'min_match' => 3,
            'symbols' => [], 'symbol_count' => 0, 'paytable' => [], 'reel_strips' => [], 'paylines' => null,
            'has_free_spins' => true, 'has_gamble' => false,
            'bonus_config' => ['playson' => [
                'game_key' => $gameKey, 'name' => trim((string) $lobby['name']), 'game' => $m['game'],
                'mult' => $mult, 'record_coin' => $coins[0], 'coins' => $coins, 'choice' => $choice,
                'connect' => $connect, 'reconnect' => $reconnect,
            ]],
            'poster_path' => $this->poster($betboy, $lobby, $code),
            'is_active' => true,
        ], fn ($v) => $v !== null));
        $this->info(($template->wasRecentlyCreated ? 'Created' : 'Updated')." template #{$template->id} {$code} — {$title}");

        // 4. bundle
        $zip = $this->zip($dir, $code);
        $bundle = $bundles->store($template, new UploadedFile($zip, basename($zip), 'application/zip', null, true),
            entry: 'index.html', notes: Str::limit("Playson client mirror (playson:fetch) of {$gameKey}", 250));
        File::delete($zip);
        $this->info("Bundle v{$bundle->version} active — {$bundle->file_count} files, entry {$bundle->entry}");

        // 5. the outcome library
        $stats = $library->stats($gameKey);
        $short = (int) $this->option('rounds') - $stats['rounds'];
        if ($short > 0) {   // empty, or an earlier import stopped part-way
            $this->line("  recording {$short} demo rounds for the outcome library…");
            $this->call('playson:sample', ['game' => $gameKey, '--rounds' => $short, '--betboy-token' => $this->option('betboy-token')]);
            $library->forget($gameKey);
            $stats = $library->stats($gameKey);
        }
        $this->info(sprintf('Outcome library: %d rounds (%d with features), return %.2f%%, top win %d× the bet',
            $stats['rounds'], $stats['features'], $stats['rtp'], intdiv($stats['max_cents'], max(1, $coins[0] * $mult))));

        // 6. games
        $category = Category::where('external_ref', 'betboy:playson')->first()
            ?? Category::firstOrCreate(['slug' => 'playson'], ['title' => 'Playson', 'position' => 3]);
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

        return self::SUCCESS;
    }
}
