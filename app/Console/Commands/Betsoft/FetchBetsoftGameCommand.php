<?php

namespace App\Console\Commands\Betsoft;

use App\Console\Commands\Kkm\FetchBetboyRecordedGame;
use App\Enums\ClientProtocol;
use App\Services\GamePlay\Betsoft\BetsoftLibrary;
use App\Services\GamePlay\Betsoft\BetsoftLiveClient;
use App\Services\GamePlay\Betsoft\BetsoftMirror;
use App\Services\GamePlay\NetEnt\BetboySite;
use App\Services\GamePlay\Protocol\BetsoftProtocol;

/**
 * Import a Betsoft slot from the Betboy lobby (see FetchBetboyRecordedGame).
 *
 *   php artisan betsoft:fetch gold_diggers
 *   php artisan betsoft:fetch --all
 */
class FetchBetsoftGameCommand extends FetchBetboyRecordedGame
{
    protected $description = 'Import a Betsoft slot from the Betboy lobby: mirror its client, capture its setup, record its outcome library';

    /** Of a session, not of the game. */
    private const array SESSION = ['RESULT', 'BALANCE', 'BONUSBALANCE', 'TIME', 'END', 'LASTHAND', 'STATE', 'KEYS', 'DEFCOIN'];

    public function __construct()
    {
        $this->signature = 'betsoft:fetch {game? : Betboy game id or name (gold_diggers, "Gold Diggers")}'.self::commonOptions();
        parent::__construct();
    }

    protected function provider(): string
    {
        return 'Betsoft';
    }

    protected function categoryRef(): string
    {
        return 'betboy:betsoft';
    }

    protected function protocol(): ClientProtocol
    {
        return ClientProtocol::Betsoft;
    }

    protected function key(): string
    {
        return 'betsoft';
    }

    protected function library(): BetsoftLibrary
    {
        return app(BetsoftLibrary::class);
    }

    protected function capture(BetboySite $betboy, string $gameKey): array
    {
        $client = BetsoftSampleCommand::open($betboy, $gameKey);
        BetsoftSampleCommand::pool($gameKey, $client);

        return ['page' => $client->page, 'config' => ['gamble' => $gameKey === 'magic_shoppe'] + self::setup($client->setup)];   // the only one with a double-up
    }

    /**
     * All lines at one coin each is what is recorded, and all the client is offered.
     *
     * @param  array<string, string>  $enter  a session's ENTER reply
     * @return array<string, mixed>
     */
    public static function setup(array $enter): array
    {
        $lines = BetsoftLiveClient::lines($enter);
        $state = isset($enter['STATE']) ? ['STATE' => $enter['STATE']] : [];

        return ['bet' => $lines, 'stake' => $lines,
            'setup' => ['LASTHAND' => 'NO', 'POSSIBLE_LINES' => (string) $lines, 'POSSIBLE_BETPERLINES' => '1', 'DEFAULTBETPERLINE' => '1']
                + $state + array_diff_key($enter, array_flip(self::SESSION))];
    }

    protected function mirror(string $page, string $dir, callable $progress, array $config = []): array
    {
        return app(BetsoftMirror::class)->mirror($page, $dir, $progress);
    }

    protected function afterLibrary(string $gameKey, array $config): void
    {
        BetsoftSampleCommand::leave($gameKey);
    }

    protected function bets(array $config): array
    {
        $options = array_map(fn (int $c) => $c * (int) $config['stake'] / 100, BetsoftProtocol::coins((array) $config['setup']));

        return [$options, "{$config['stake']} lines, ".count($options).' coins, bets '.$options[0].'–'.end($options)];
    }
}
