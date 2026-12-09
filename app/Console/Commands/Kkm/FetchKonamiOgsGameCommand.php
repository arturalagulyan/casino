<?php

namespace App\Console\Commands\Kkm;

use App\Enums\ClientProtocol;
use App\Services\GamePlay\Kkm\KonamiOgsLibrary;
use App\Services\GamePlay\Kkm\KonamiOgsMirror;
use App\Services\GamePlay\NetEnt\BetboySite;

/**
 * Import a Konami "All Aboard" (OGS, `allaboard*_knm`) slot from the Betboy
 * lobby (see FetchBetboyRecordedGame).
 *
 *   php artisan konami-ogs:fetch allaboardgowest_knm
 *   php artisan konami-ogs:fetch --all
 */
class FetchKonamiOgsGameCommand extends FetchBetboyRecordedGame
{
    protected $description = 'Import a Konami All Aboard slot from the Betboy lobby: mirror its client, capture its setup, record its outcome library';

    /** The launch the setup came from — the mirror loads the page from it. */
    private ?string $launch = null;

    public function __construct()
    {
        $this->signature = 'konami-ogs:fetch {game? : Betboy game id or name (allaboardgowest_knm, "All Aboard Go West")}'.self::commonOptions();
        parent::__construct();
    }

    protected function provider(): string
    {
        return 'Konami';
    }

    protected function handles(array $lobby): bool
    {
        return (bool) preg_match('/^allaboard\w+_knm$/', (string) $lobby['stringId']);
    }

    protected function protocol(): ClientProtocol
    {
        return ClientProtocol::KonamiOgs;
    }

    protected function key(): string
    {
        return 'konami_ogs';
    }

    protected function library(): KonamiOgsLibrary
    {
        return app(KonamiOgsLibrary::class);
    }

    protected function capture(BetboySite $betboy, string $gameKey): array
    {
        $client = KonamiOgsSampleCommand::open($betboy, $gameKey);
        KonamiOgsSampleCommand::keep($gameKey, $client->round());
        $this->launch = $client->launch;
        $init = $client->init;
        unset($init['session'], $init['balance']);

        return ['page' => $client->page, 'config' => ['stake' => $client->stake(), 'init' => $init]];
    }

    protected function mirror(string $page, string $dir, callable $progress, array $config = []): array
    {
        $launch = $this->launch ?? app(BetboySite::class)->launchUrl((string) $config['game_key']);

        return app(KonamiOgsMirror::class)->mirror($page, $launch, $dir, $progress);
    }

    protected function bets(array $config): array
    {
        $init = (array) $config['init'];
        $options = [];
        foreach ((array) $init['denoms'] as $d) {
            foreach ((array) $init['bet_levels'] as $b) {
                $options[] = round((int) $init['numLines'] * (int) $b * (int) $d / 100, 2);
            }
        }
        $options = array_values(array_unique($options));
        sort($options);

        return [$options, "{$init['numLines']} lines, ".count((array) $init['bet_levels']).' bet levels, recorded at '.$config['stake'].' credits'];
    }
}
