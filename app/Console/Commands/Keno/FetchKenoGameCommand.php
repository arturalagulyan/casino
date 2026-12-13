<?php

namespace App\Console\Commands\Keno;

use App\Console\Commands\Concerns\ImportsBetboyGames;
use App\Enums\BankType;
use App\Enums\ClientProtocol;
use App\Enums\Currency;
use App\Enums\GameEngine;
use App\Models\Category;
use App\Models\Game;
use App\Models\GameTemplate;
use App\Services\GamePlay\BundleManager;
use App\Services\GamePlay\Keno\KenoMath;
use App\Services\GamePlay\Keno\KenoMirror;
use App\Services\GamePlay\Keno\KenoServer;
use App\Services\GamePlay\NetEnt\BetboySite;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Import Betboy's Keno Austria (provider Austria) the way crash:fetch imports
 * the crash games:
 *
 *  1. launch it there as a DEMO session and take its page (the client)
 *  2. mirror the client off the static host ({@see KenoMirror}) and check its
 *     paytable is the one we pay ({@see KenoMath::PAYTABLE})
 *  3. create/refresh the GameTemplate (client protocol Keno) with the files as
 *     its active bundle
 *  4. create/refresh a Game in each shop, in the Austria category
 *
 * No outcome library: the draws are ours ({@see KenoServer}), shared by every
 * player, one every 180 s.
 *
 *   php artisan keno:fetch
 */
class FetchKenoGameCommand extends Command
{
    use ImportsBetboyGames;

    /** Stakes a ticket may carry: chips are the lowest three, the limits the ends */
    public const array OPTIONS = [0.5, 1, 2, 5, 10, 20, 50];

    protected $signature = 'keno:fetch
        {game=keno_austria : Betboy game id}
        {--code=KenoAustria : Template code}
        {--shop=* : Shop id or name to add the game to (repeatable; default: every shop)}
        {--currency=EUR : Pricing currency of the stakes}
        {--max-win=5000 : Per-shop max win (× the stake; the paytable tops at 5000)}
        {--poster= : Poster image URL (default: the Betboy lobby tile)}
        {--betboy-token= : Betboy AuthByToken token (default: BETBOY_TOKEN)}';

    protected $description = 'Import Betboy\'s Keno Austria: mirror its client, run its draws ourselves';

    public function handle(BetboySite $betboy, KenoMirror $mirror, BundleManager $bundles): int
    {
        $betboy->withToken($this->option('betboy-token') ?: null);
        if ($this->shops() === null) {
            return self::FAILURE;
        }
        try {
            $this->import($betboy, $mirror, $bundles);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function import(BetboySite $betboy, KenoMirror $mirror, BundleManager $bundles): void
    {
        $lobby = $betboy->game((string) $this->argument('game'));
        $gameKey = (string) $lobby['stringId'];
        $launch = $betboy->launchUrl($gameKey);
        $page = Http::withUserAgent('Mozilla/5.0')->timeout(60)->retry(3, 2000, throw: false)->get($launch);
        if (! $page->successful() || ! str_contains($page->body(), 'var SESSION')) {
            throw new RuntimeException("{$gameKey}: Betboy's launch {$launch} gave HTTP {$page->status()}");
        }
        $this->line("  launched {$launch}");

        $code = (string) $this->option('code');
        $existing = GameTemplate::query()->where('code', $code)->first();
        if ($existing && ($existing->bonus_config['keno']['game_key'] ?? null) !== $gameKey) {
            throw new RuntimeException("Template code {$code} is taken by #{$existing->id} {$existing->code} ({$existing->title}) — pass another --code.");
        }
        $dir = storage_path("app/game-fetch/{$code}");
        $staging = storage_path('app/game-fetch/_incoming-'.getmypid());
        $this->info('Mirroring the client…');
        try {
            $m = $mirror->mirror($page->body(), $staging, fn (string $rel) => $this->output->write("\r  <fg=gray>·</> ".mb_strimwidth($rel, 0, 100).'   '));
            $this->newLine();
            $this->checkPaytable((string) File::get("{$staging}/gmken.js"));
        } catch (RuntimeException $e) {
            File::deleteDirectory($staging);
            throw $e;
        }
        File::deleteDirectory($dir);
        File::moveDirectory($staging, $dir);
        $this->table([], [['files', "{$m['files']} ({$m['fetched']} downloaded)"],
            ['not on the host', $m['missing'] === [] ? '—' : count($m['missing']).' (e.g. '.implode(', ', array_slice($m['missing'], 0, 3)).')'],
            ['mirrored to', $dir]]);
        $this->line('  paytable as ours — return by numbers picked: '
            .implode(' ', array_map(fn (int $k) => "{$k}:".number_format(KenoMath::rtp($k) * 100, 1).'%', range(1, 10))));

        $title = trim((string) $lobby['name']);
        $currency = Currency::tryFrom(strtoupper((string) $this->option('currency'))) ?? Currency::EUR;
        $template = GameTemplate::updateOrCreate(['code' => $code], array_filter([
            'title' => $title,
            'engine' => GameEngine::Internal,
            'device' => 'both',
            'bank_type' => BankType::Slots,
            'client_protocol' => ClientProtocol::Keno,
            'pricing_currency' => $currency,
            'default_denomination' => 1,
            'default_bet_options' => self::OPTIONS,
            'reel_count' => 1, 'row_count' => 1, 'min_match' => 1,
            'symbols' => [], 'symbol_count' => 0, 'paytable' => [], 'reel_strips' => [], 'paylines' => null,
            'has_free_spins' => false, 'has_gamble' => false,
            'bonus_config' => ['keno' => ['game_key' => $gameKey, 'cycle' => KenoServer::CYCLE]],
            'poster_path' => $this->poster($betboy, $lobby, $code),
            'is_active' => true,
        ], fn ($v) => $v !== null));
        $this->info(($template->wasRecentlyCreated ? 'Created' : 'Updated')." template #{$template->id} {$code} — {$title}");

        $zip = $this->zip($dir, $code);
        $bundle = $bundles->store($template, new UploadedFile($zip, basename($zip), 'application/zip', null, true),
            entry: 'index.html', notes: Str::limit("Keno Austria client mirror (keno:fetch) of {$gameKey}", 250));
        File::delete($zip);
        $this->info("Bundle v{$bundle->version} active — {$bundle->file_count} files, entry {$bundle->entry}");

        $category = Category::where('external_ref', 'betboy:austria')->first()
            ?? Category::firstOrCreate(['slug' => 'austria'], ['title' => 'Austria', 'position' => 3]);
        foreach ($this->shops() ?? [] as $shop) {
            $row = Game::updateOrCreate(['shop_id' => $shop->id, 'template_id' => $template->id], [
                'title' => $title, 'bank_type' => BankType::Slots, 'rtp_percent' => (int) round(KenoMath::rtp(10) * 100),
                'max_win_multiplier' => (int) $this->option('max-win'), 'reserve_percent' => 4,
                'bet_options' => self::OPTIONS, 'denomination' => 1, 'pricing_currency' => $currency, 'is_visible' => true,
            ]);
            $row->categories()->syncWithoutDetaching([$category->id]);
            $this->line("  <fg=green>✓</> game #{$row->id} in shop {$shop->name}");
        }
        $this->info('Done. Try it: '.url("/games/demo/{$code}"));
    }

    /** The client's `this.paytable` (gmken.js: "x3" / "-") must be what KenoMath pays */
    private function checkPaytable(string $js): void
    {
        if (! preg_match('#this\.paytable\s*=\s*\[(.*?)\];#s', $js, $m)) {
            throw new RuntimeException('gmken.js: no this.paytable');
        }
        preg_match_all('#\[([^\[\]]*)\]#', $m[1], $rows);
        $table = array_map(fn (string $row) => array_map(fn (string $c) => (int) ltrim(trim($c, " \t\n\"'"), 'x'),
            explode(',', $row)), $rows[1]);
        if ($table !== KenoMath::PAYTABLE) {
            throw new RuntimeException('gmken.js: the client\'s paytable is not KenoMath::PAYTABLE — '.json_encode($table));
        }
    }
}
