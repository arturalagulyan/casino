<?php

namespace App\Console\Commands\Kkm;

use App\Enums\ClientProtocol;
use App\Services\GamePlay\Kkm\MascotLibrary;
use App\Services\GamePlay\Kkm\MascotLiveClient;
use App\Services\GamePlay\Kkm\MascotMirror;
use App\Services\GamePlay\NetEnt\BetboySite;

/**
 * Import a Mascot Gaming slot from the Betboy lobby (see FetchBetboyRecordedGame):
 * the plain spin's library, and one per regular bought feature (`regular:<id>`).
 *
 *   php artisan mascot:fetch hello_win
 *   php artisan mascot:fetch --all
 */
class FetchMascotGameCommand extends FetchBetboyRecordedGame
{
    protected $description = 'Import a Mascot slot from the Betboy lobby: mirror its client, capture its setup, record its outcome library';

    public function __construct()
    {
        $this->signature = 'mascot:fetch {game? : Betboy game id or name (hello_win, "Hello Win")}'.self::commonOptions();
        parent::__construct();
    }

    protected function provider(): string
    {
        return 'Mascot';
    }

    protected function protocol(): ClientProtocol
    {
        return ClientProtocol::Mascot;
    }

    protected function key(): string
    {
        return 'mascot';
    }

    protected function library(): MascotLibrary
    {
        return app(MascotLibrary::class);
    }

    protected function capture(BetboySite $betboy, string $gameKey): array
    {
        $client = MascotSampleCommand::open($betboy, $gameKey);
        MascotSampleCommand::keep($gameKey, '', $client->round());
        $init = $client->init;
        unset($init['balance'], $init['netPosition'], $init['homeURL']);
        if (isset($init['buyin']) && is_array($init['buyin'])) {
            unset($init['buyin']['offer']);   // the day's offer: not served
        }
        $modes = [];
        foreach ((array) ($init['buyin']['regular'] ?? []) as $o) {
            $modes['regular:'.(int) $o['id']] = (int) $o['bet'];
        }

        return ['page' => $client->page, 'config' => [
            'stake' => $client->stake(), 'init' => $init, 'gamble' => ! empty($init['riskWheels']),
            // a bought feature's price, in spins (the console's "× the bet")
            'modes' => $modes,
            'modes_recorded' => array_keys($modes),
        ]];
    }

    protected function mirror(string $page, string $dir, callable $progress, array $config = []): array
    {
        return app(MascotMirror::class)->mirror($page, $dir, $progress);
    }

    protected function modes(array $config): array
    {
        return ['', ...array_keys((array) ($config['modes'] ?? []))];
    }

    /** Bought features: fewer (each is a whole feature — many requests under the host's rate limit). */
    protected function modeRounds(int $rounds): int
    {
        return (int) ceil($rounds / 20);
    }

    protected function bets(array $config): array
    {
        $init = (array) $config['init'];
        $options = array_map(fn ($b) => round((int) $b * (int) $init['betCoins'] / 100, 2), (array) $init['bets']);
        sort($options);

        return [array_values(array_unique($options)), count($options).' bets × '.$init['betCoins'].' coins'
            .(($config['modes'] ?? []) ? ', bought features '.implode(', ', array_keys($config['modes'])) : '')];
    }
}
