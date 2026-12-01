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
use App\Services\GamePlay\BundleManager;
use App\Services\GamePlay\Crash\CrashMirror;
use App\Services\GamePlay\NetEnt\BetboySite;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Import one of Betboy's "Crash Games" (Aviator, JetX, Rocketman, Plinko) the
 * way apollo:fetch imports Apollo slots:
 *
 *  1. launch it there as a DEMO session and take its page (the client)
 *  2. mirror the client off the static host ({@see CrashMirror})
 *  3. create/refresh the GameTemplate (client protocol Crash, its kind) and
 *     upload the files as its active bundle (entry: the page)
 *  4. create/refresh a Game in each shop, in the Crash Games category
 *
 * No outcome library: a crash round's result depends on when the player
 * cashes out, so rounds are drawn live from the shop's RTP (see CrashMath /
 * PlinkoServer); Plinko's payout tables come from Betboy's demo server.
 *
 *   php artisan crash:fetch aviator_spribe
 *   php artisan crash:fetch --all
 */
class FetchCrashGameCommand extends Command
{
    use ImportsBetboyGames;

    /** Betboy id => our kind, template code, bet options */
    public const array GAMES = [
        'aviator_spribe' => ['aviator', 'Aviator', [0.1, 0.3, 0.5, 1, 5, 10, 50, 100]],
        'jetx_ssg' => ['jetx', 'JetX', [0.1, 0.5, 1, 2, 5, 10, 50, 100]],
        'rocketman_elbet' => ['rocketman', 'Rocketman', [0.01, 0.03, 0.05, 0.1, 0.5, 1, 5, 10, 50, 100]],
        'plinko_stake' => ['plinko', 'Plinko', [0.1, 0.2, 0.5, 1, 2, 5, 10, 50, 100]],
    ];

    protected $signature = 'crash:fetch
        {game? : Betboy game id or name (aviator_spribe, "JetX")}
        {--all : Every game of Betboy\'s Crash Games}
        {--code= : Template code (default: the game\'s name)}
        {--shop=* : Shop id or name to add the game to (repeatable; default: every shop)}
        {--currency=EUR : Pricing currency of the stakes}
        {--rtp=96 : Per-shop RTP %}
        {--max-win=5000 : Per-shop max win (× bet) — also the highest crash point a bet can see}
        {--poster= : Poster image URL (default: the Betboy lobby tile)}
        {--betboy-token= : Betboy AuthByToken token (default: BETBOY_TOKEN)}';

    protected $description = 'Import a Betboy crash game (Aviator, JetX, Rocketman, Plinko): mirror its client, serve its rounds ourselves';

    public function handle(BetboySite $betboy, CrashMirror $mirror, BundleManager $bundles): int
    {
        $betboy->withToken($this->option('betboy-token') ?: null);
        if ($this->shops() === null) {
            return self::FAILURE;
        }
        $keys = $this->option('all') ? array_keys(self::GAMES) : [(string) $this->argument('game')];
        if ($keys === ['']) {
            $this->error('Name a game, or pass --all.');

            return self::FAILURE;
        }
        $failed = [];
        foreach ($keys as $key) {
            $this->newLine();
            $this->info("━━ {$key}");
            try {
                $this->import($betboy, $mirror, $bundles, $key);
            } catch (RuntimeException $e) {
                $this->error($e->getMessage());
                $failed[] = $key;
            }
        }
        if ($failed !== []) {
            $this->error('Failed: '.implode(', ', $failed));
        }

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }

    private function import(BetboySite $betboy, CrashMirror $mirror, BundleManager $bundles, string $key): void
    {
        $lobby = $betboy->game($key);
        $gameKey = (string) $lobby['stringId'];
        [$kind, $defaultCode, $options] = self::GAMES[$gameKey] ?? throw new RuntimeException("{$gameKey} is not one of Betboy's crash games");

        // 1. a demo session's page
        $launch = $betboy->launchUrl($gameKey);
        $page = Http::withUserAgent('Mozilla/5.0')->timeout(60)->retry(3, 2000, throw: false)->get($launch);
        if (! $page->successful() || ! str_contains($page->body(), '<html')) {
            throw new RuntimeException("{$gameKey}: Betboy's launch {$launch} gave HTTP {$page->status()}");
        }
        $this->line("  launched {$launch}");

        // Plinko's payout tables and the replies its page needs, from the demo server
        $crash = ['kind' => $kind, 'game_key' => $gameKey, 'name' => trim((string) $lobby['name'])];
        if ($kind === 'plinko') {
            $crash += $this->plinkoSetup(rtrim($launch, '/').'/st/ws');
        }

        // 2. the client
        $code = (string) (($this->option('all') ? null : $this->option('code')) ?: $defaultCode);
        $existing = GameTemplate::query()->where('code', $code)->first();
        if ($existing && ($existing->bonus_config['crash']['game_key'] ?? null) !== $gameKey) {
            throw new RuntimeException("Template code {$code} is taken by #{$existing->id} {$existing->code} ({$existing->title}) — pass another --code.");
        }
        $dir = storage_path("app/game-fetch/{$code}");
        $staging = storage_path('app/game-fetch/_incoming-'.getmypid());
        $this->info('Mirroring the client…');
        try {
            $m = $mirror->mirror($kind, $page->body(), $launch, $staging, fn (string $rel) => $this->output->write("\r  <fg=gray>·</> ".mb_strimwidth($rel, 0, 100).'   '));
            $this->newLine();
        } catch (RuntimeException $e) {
            File::deleteDirectory($staging);
            throw $e;
        }
        File::deleteDirectory($dir);
        File::moveDirectory($staging, $dir);
        $this->line("  {$m['files']} files ({$m['fetched']} downloaded) → {$dir}");

        // 3. template + bundle
        $title = trim((string) $lobby['name']);
        $currency = Currency::tryFrom(strtoupper((string) $this->option('currency'))) ?? Currency::EUR;
        $template = GameTemplate::updateOrCreate(['code' => $code], array_filter([
            'title' => $title,
            'engine' => GameEngine::Internal,
            'device' => 'both',
            'bank_type' => BankType::Slots,
            'client_protocol' => ClientProtocol::Crash,
            'pricing_currency' => $currency,
            'default_denomination' => 1,
            'default_bet_options' => $options,
            'reel_count' => 1, 'row_count' => 1, 'min_match' => 1,
            'symbols' => [], 'symbol_count' => 0, 'paytable' => [], 'reel_strips' => [], 'paylines' => null,
            'has_free_spins' => false, 'has_gamble' => false,
            'bonus_config' => ['crash' => $crash],
            'poster_path' => $this->poster($betboy, $lobby, $code),
            'is_active' => true,
        ], fn ($v) => $v !== null));
        $this->info(($template->wasRecentlyCreated ? 'Created' : 'Updated')." template #{$template->id} {$code} — {$title}");

        $zip = $this->zip($dir, $code);
        $bundle = $bundles->store($template, new UploadedFile($zip, basename($zip), 'application/zip', null, true),
            entry: 'index.html', notes: Str::limit("Crash game client mirror (crash:fetch) of {$gameKey}", 250));
        File::delete($zip);
        $this->info("Bundle v{$bundle->version} active — {$bundle->file_count} files, entry {$bundle->entry}");

        // 4. games
        $category = Category::where('external_ref', 'betboy:crash_games')->first()
            ?? Category::firstOrCreate(['slug' => 'crash-games'], ['title' => 'Crash Games', 'position' => 40]);
        foreach ($this->shops() ?? [] as $shop) {
            $row = Game::updateOrCreate(['shop_id' => $shop->id, 'template_id' => $template->id], [
                'title' => $title, 'bank_type' => BankType::Slots, 'rtp_percent' => (int) $this->option('rtp'),
                'max_win_multiplier' => (int) $this->option('max-win'), 'reserve_percent' => 4,
                'bet_options' => $options, 'denomination' => 1, 'pricing_currency' => $currency, 'is_visible' => true,
            ]);
            $row->categories()->syncWithoutDetaching([$category->id]);
            $this->line("  <fg=green>✓</> game #{$row->id} in shop {$shop->name}");
        }
        $this->info('Done. Try it: '.url("/games/demo/{$code}"));
    }

    /**
     * Plinko's payout tables (PlinkoPayouts) and the replies its page needs as
     * they are (CurrencyConversionRate), asked of the demo session's GraphQL.
     *
     * @return array{payouts: list<array{rows: int, risk: string, payouts: list<float>}>, graphql: array<string, string>}
     */
    private function plinkoSetup(string $endpoint): array
    {
        $queries = [
            'PlinkoPayouts' => "query PlinkoPayouts {\n  info {\n    plinkoPayouts {\n      payouts\n      rows\n      risk\n    }\n  }\n}\n",
            'CurrencyConversionRate' => "query CurrencyConversionRate {\n  info {\n    currencies {\n      name\n      eur: value(fiatCurrency: eur)\n      jpy: value(fiatCurrency: jpy)\n      usd: value(fiatCurrency: usd)\n      brl: value(fiatCurrency: brl)\n      cad: value(fiatCurrency: cad)\n      cny: value(fiatCurrency: cny)\n      idr: value(fiatCurrency: idr)\n      inr: value(fiatCurrency: inr)\n      krw: value(fiatCurrency: krw)\n      php: value(fiatCurrency: php)\n      rub: value(fiatCurrency: rub)\n      mxn: value(fiatCurrency: mxn)\n      dkk: value(fiatCurrency: dkk)\n    }\n  }\n}\n",
        ];
        $graphql = [];
        foreach ($queries as $name => $query) {
            $r = Http::withUserAgent('Mozilla/5.0')->timeout(60)->retry(3, 2000, throw: false)->post($endpoint, ['query' => $query, 'variables' => (object) []]);
            if (! $r->successful() || ! is_array($r->json('data'))) {
                throw new RuntimeException("Plinko: {$name} from {$endpoint} — HTTP {$r->status()}");
            }
            $graphql[$name] = (string) json_encode($r->json());
        }
        $payouts = array_values(array_map(fn (array $p) => ['rows' => (int) $p['rows'], 'risk' => (string) $p['risk'],
            'payouts' => array_map('floatval', (array) $p['payouts'])], (array) (json_decode($graphql['PlinkoPayouts'], true)['data']['info']['plinkoPayouts'] ?? [])));
        if (count($payouts) !== 27) {
            throw new RuntimeException('Plinko: expected 27 payout tables (rows 8–16 × 3 risks), got '.count($payouts));
        }

        return ['payouts' => $payouts, 'graphql' => $graphql];
    }
}
