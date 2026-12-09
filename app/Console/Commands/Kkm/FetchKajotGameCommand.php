<?php

namespace App\Console\Commands\Kkm;

use App\Enums\ClientProtocol;
use App\Services\GamePlay\Kkm\KajotLibrary;
use App\Services\GamePlay\Kkm\KajotMirror;
use App\Services\GamePlay\NetEnt\BetboySite;

/**
 * Import a Kajot slot from the Betboy lobby (see FetchBetboyRecordedGame).
 *
 *   php artisan kajot:fetch vikings_kjt_html
 *   php artisan kajot:fetch --all
 */
class FetchKajotGameCommand extends FetchBetboyRecordedGame
{
    protected $description = 'Import a Kajot slot from the Betboy lobby: mirror its client, capture its setup, record its outcome library';

    public function __construct()
    {
        $this->signature = 'kajot:fetch {game? : Betboy game id or name (vikings_kjt_html, "Vikings")}'.self::commonOptions();
        parent::__construct();
    }

    protected function provider(): string
    {
        return 'Kajot';
    }

    protected function protocol(): ClientProtocol
    {
        return ClientProtocol::Kajot;
    }

    protected function key(): string
    {
        return 'kajot';
    }

    protected function library(): KajotLibrary
    {
        return app(KajotLibrary::class);
    }

    protected function capture(BetboySite $betboy, string $gameKey): array
    {
        $client = KajotSampleCommand::open($betboy, $gameKey);
        KajotSampleCommand::keep($gameKey, $client->round(''));

        return ['page' => $client->page, 'config' => [
            'id' => $client->game, 'stake' => $client->stake(),
            'settings' => $client->settings, 'init' => $client->init,
        ]];
    }

    protected function mirror(string $page, string $dir, callable $progress, array $config = []): array
    {
        $symbols = array_column((array) ($config['init']['logic']['symbols'] ?? []), 'name');

        return app(KajotMirror::class)->mirror($page, $dir, $progress, array_map('strval', $symbols));
    }

    protected function bets(array $config): array
    {
        $logic = (array) ($config['init']['logic'] ?? []);
        $bets = array_map('intval', (array) ($logic['bet_set'] ?? [10]));
        $coins = array_map('intval', (array) ($logic['coins'] ?? [1]));
        $options = [];
        foreach ($coins as $c) {
            foreach ($bets as $b) {
                $options[] = round($b * $c / 100, 2);
            }
        }
        $options = array_values(array_unique($options));
        sort($options);

        return [$options, count($bets).' bets × '.count($coins).' coins, recorded at '.$config['stake'].' cents'];
    }
}
