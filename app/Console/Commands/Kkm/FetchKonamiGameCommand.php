<?php

namespace App\Console\Commands\Kkm;

use App\Enums\ClientProtocol;
use App\Services\GamePlay\Kkm\KonamiLibrary;
use App\Services\GamePlay\Kkm\KonamiLiveClient;
use App\Services\GamePlay\Kkm\KonamiMirror;
use App\Services\GamePlay\NetEnt\BetboySite;

/**
 * Import a Konami (Socket.IO, `*_knm_html`) slot from the Betboy lobby (see
 * FetchBetboyRecordedGame). The All Aboard games (`allaboard*_knm`) are
 * konami-ogs:fetch's.
 *
 *   php artisan konami:fetch wonderrose_knm_html
 *   php artisan konami:fetch --all
 */
class FetchKonamiGameCommand extends FetchBetboyRecordedGame
{
    protected $description = 'Import a Konami slot from the Betboy lobby: mirror its client, capture its setup, record its outcome library';

    public function __construct()
    {
        $this->signature = 'konami:fetch {game? : Betboy game id or name (wonderrose_knm_html, "Wonder Rose")}'.self::commonOptions();
        parent::__construct();
    }

    protected function provider(): string
    {
        return 'Konami';
    }

    protected function handles(array $lobby): bool
    {
        return str_ends_with((string) $lobby['stringId'], '_knm_html');
    }

    protected function protocol(): ClientProtocol
    {
        return ClientProtocol::Konami;
    }

    protected function key(): string
    {
        return 'konami';
    }

    protected function library(): KonamiLibrary
    {
        return app(KonamiLibrary::class);
    }

    protected function capture(BetboySite $betboy, string $gameKey): array
    {
        $client = KonamiSampleCommand::open($betboy, $gameKey);
        KonamiSampleCommand::keep($gameKey, $client->round());
        $client->close();

        return ['page' => $client->page, 'config' => [
            'lines' => $client->spinArgs()['lines'], 'stake' => $client->stake(),
            'open' => $client->open, 'reels' => $client->reels,
        ]];
    }

    /**
     * The free-game choice (Wonder Rose's 20/10/5 games): KonamiProtocol serves a
     * player's choice from a recorded round that made it — a pool of feature
     * rounds (never drawn as outcomes) tops up each choice the library is short of.
     */
    protected function afterLibrary(string $gameKey, array $config): void
    {
        $have = KonamiSampleCommand::freeGameChoices($gameKey);
        if ($have === []) {
            return;   // no such choice in this game
        }
        $want = 0;
        foreach (range(0, KonamiLiveClient::choices($gameKey) - 1) as $i) {
            $want += max(0, KonamiSampleCommand::POOL_EACH - ($have[$i] ?? 0));
        }
        $this->line('  free-game choices recorded: '.json_encode($have).($want > 0 ? " — recording {$want} more feature rounds into the pool…" : ''));
        if ($want > 0) {
            $this->call('konami:sample', array_filter(['game' => $gameKey, '--rounds' => $want, '--mode' => 'pool',
                '--betboy-token' => $this->option('betboy-token')], fn ($v) => $v !== null));
            $this->line('  free-game choices now: '.json_encode(KonamiSampleCommand::freeGameChoices($gameKey)));
        }
    }

    protected function mirror(string $page, string $dir, callable $progress, array $config = []): array
    {
        return app(KonamiMirror::class)->mirror($page, $dir, $progress);
    }

    protected function bets(array $config): array
    {
        $bet = (array) ($config['open']['bet'] ?? []);
        $per = (int) $config['stake'];   // a spin at bet 1, denom 1, as charged
        $options = [];
        foreach ((array) ($bet['denoms'] ?? [1]) as $d) {
            foreach ((array) ($bet['bets'] ?? [1]) as $b) {
                $options[] = round($per * (int) $b * (int) $d / 100, 2);
            }
        }
        $options = array_values(array_unique($options));
        sort($options);

        return [$options, "{$config['lines']} lines, ".count((array) ($bet['bets'] ?? [])).' bets × '.count((array) ($bet['denoms'] ?? [])).' denoms, recorded at '.$config['stake'].' cents'];
    }
}
