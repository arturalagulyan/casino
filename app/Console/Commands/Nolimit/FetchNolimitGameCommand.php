<?php

namespace App\Console\Commands\Nolimit;

use App\Console\Commands\Kkm\FetchBetboyRecordedGame;
use App\Enums\ClientProtocol;
use App\Services\GamePlay\NetEnt\BetboySite;
use App\Services\GamePlay\Nolimit\NolimitLibrary;
use App\Services\GamePlay\Nolimit\NolimitLiveClient;
use App\Services\GamePlay\Nolimit\NolimitMirror;

/**
 * Import a Nolimit City slot from the Betboy lobby (see FetchBetboyRecordedGame):
 * the plain spin's library and one per bought feature or boosted bet a demo's
 * credits can pay for; the others are left off the client's list.
 *
 *   php artisan nolimit:fetch deadwood_nl
 *   php artisan nolimit:fetch --all
 */
class FetchNolimitGameCommand extends FetchBetboyRecordedGame
{
    protected $description = 'Import a Nolimit City slot from the Betboy lobby: mirror its client, capture its setup, record its outcome library';

    /** A demo's credits, cents. */
    private const int CREDITS = 10000;

    public function __construct()
    {
        $this->signature = 'nolimit:fetch {game? : Betboy game id or name (deadwood_nl, "Deadwood")}'.self::commonOptions();
        parent::__construct();
    }

    protected function provider(): string
    {
        return 'Nolimit city';
    }

    protected function categoryRef(): string
    {
        return 'betboy:nolimit_city';
    }

    protected function protocol(): ClientProtocol
    {
        return ClientProtocol::Nolimit;
    }

    protected function key(): string
    {
        return 'nolimit';
    }

    protected function library(): NolimitLibrary
    {
        return app(NolimitLibrary::class);
    }

    protected function capture(BetboySite $betboy, string $gameKey): array
    {
        $client = NolimitSampleCommand::open($betboy, $gameKey);
        NolimitSampleCommand::pool($gameKey, $client);

        return ['page' => $client->page, 'config' => self::setup($client->setup)];
    }

    /** @param array<string, mixed> $init a session's init reply @return array<string, mixed> */
    public static function setup(array $init): array
    {
        $levels = NolimitLiveClient::levels($init);
        $bet = min($levels);
        $modes = [];
        foreach ((array) ($init['game']['featureBuyTimesBetValue'] ?? []) as $f) {
            $modes[(string) $f['name']] = (float) $f['price'];
        }
        unset($init['balance'], $init['balances']);
        $init['betLevels']['bet'] = number_format($bet / 100, 2, '.', '');

        return ['bet' => $bet, 'stake' => $bet, 'setup' => $init,
            'modes' => $modes,   // a bought feature's (a boosted bet's) price, in bets
            'modes_recorded' => array_map('strval', array_keys(array_filter($modes, fn (float $p) => $p * $bet <= self::CREDITS)))];
    }

    protected function mirror(string $page, string $dir, callable $progress, array $config = []): array
    {
        return app(NolimitMirror::class)->mirror($page, $dir, $progress, array_map('strval', array_keys((array) ($config['modes'] ?? []))));
    }

    protected function modes(array $config): array
    {
        // plain spins first, then the dearest: what cannot buy that any more buys the cheaper
        $modes = array_intersect_key((array) ($config['modes'] ?? []), array_flip((array) ($config['modes_recorded'] ?? [])));
        arsort($modes);

        return ['', ...array_map('strval', array_keys($modes))];
    }

    /** A boosted bet's spins are played like plain ones; a feature's fewer, the dearer the fewer (a demo affords 500 bets in all). */
    protected function modeTarget(string $mode, array $config, int $rounds): int
    {
        $price = max(1.0, (float) ($config['modes'][$mode] ?? 100));

        return match (true) {
            $price < 5 => (int) ceil($rounds / 2),
            $price <= 100 => (int) ceil($rounds / 50),
            default => max(min(10, $rounds), (int) ceil($rounds / 50 * 100 / $price)),
        };
    }

    protected function afterLibrary(string $gameKey, array $config): void
    {
        NolimitSampleCommand::leave($gameKey);
    }

    protected function bets(array $config): array
    {
        $levels = NolimitLiveClient::levels($config['setup']);
        sort($levels);
        $options = array_map(fn (int $b) => $b / 100, $levels);

        return [$options, count($options).' bet levels '.$options[0].'–'.end($options)
            .($config['modes'] ? ', features '.implode(', ', array_map(fn ($k, $v) => "{$k}×{$v}", array_keys($config['modes']), $config['modes'])) : '')];
    }
}
