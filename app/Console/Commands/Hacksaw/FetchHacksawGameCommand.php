<?php

namespace App\Console\Commands\Hacksaw;

use App\Console\Commands\Kkm\FetchBetboyRecordedGame;
use App\Enums\ClientProtocol;
use App\Models\GameTemplate;
use App\Models\HacksawRound;
use App\Services\GamePlay\Hacksaw\HacksawLibrary;
use App\Services\GamePlay\Hacksaw\HacksawMirror;
use App\Services\GamePlay\NetEnt\BetboySite;
use App\Services\GamePlay\Protocol\HacksawProtocol;

/**
 * Import a Hacksaw Gaming slot from the Betboy lobby (see FetchBetboyRecordedGame):
 * the plain spin's library, and one per bought bonus game (mode = its bonusGameId).
 *
 *   php artisan hacksaw:fetch magicpiggy_hs
 *   php artisan hacksaw:fetch --all
 */
class FetchHacksawGameCommand extends FetchBetboyRecordedGame
{
    protected $description = 'Import a Hacksaw slot from the Betboy lobby: mirror its client, capture its setup, record its outcome library';

    public function __construct()
    {
        $this->signature = 'hacksaw:fetch {game? : Betboy game id or name (magicpiggy_hs, "Magic Piggy")}'.self::commonOptions();
        parent::__construct();
    }

    protected function provider(): string
    {
        return 'Hacksaw';
    }

    protected function protocol(): ClientProtocol
    {
        return ClientProtocol::Hacksaw;
    }

    protected function key(): string
    {
        return 'hacksaw';
    }

    protected function library(): HacksawLibrary
    {
        return app(HacksawLibrary::class);
    }

    protected function capture(BetboySite $betboy, string $gameKey): array
    {
        $client = HacksawSampleCommand::open($betboy, $gameKey);
        $info = $client->gameInfo();
        HacksawSampleCommand::keep($gameKey, '', $client->round());
        $auth = $client->auth;
        foreach (['accountBalance', 'serverTime', 'sessionUuid', 'playerId', 'roundId', 'statusCode', 'statusMessage'] as $k) {
            unset($auth[$k]);
        }
        $modes = [];
        foreach ((array) ($auth['bonusGames'] ?? []) as $g) {
            $modes[(string) $g['bonusGameId']] = (int) $g['betCostMultiplier'];
        }

        return ['page' => $client->page, 'config' => [
            'game_id' => $client->gameId, 'bet' => $client->bet(), 'stake' => $client->bet(), 'auth' => $auth, 'game_info' => $info,
            // a bought bonus game's price, in bets (the console's "× the bet")
            'modes' => $modes,
            'modes_recorded' => array_keys($modes),
        ]];
    }

    protected function mirror(string $page, string $dir, callable $progress, array $config = []): array
    {
        return app(HacksawMirror::class)->mirror($page, $dir, $progress);
    }

    protected function modes(array $config): array
    {
        return ['', ...array_keys((array) ($config['modes'] ?? []))];
    }

    /** Bought bonus games: fewer (a demo session affords few at 100–200 bets each). */
    protected function modeRounds(int $rounds): int
    {
        return (int) ceil($rounds / 15);
    }

    /** Fields named like money that are not (see HacksawProtocol::notMoney), from the whole library. */
    protected function afterLibrary(string $gameKey, array $config): void
    {
        $notMoney = [];
        HacksawRound::query()->where('game_key', $gameKey)->select(['id', 'steps'])
            ->chunkById(200, function ($rounds) use (&$notMoney) {
                $notMoney = array_values(array_unique([...$notMoney, ...HacksawProtocol::notMoney($rounds)]));
            });
        sort($notMoney);
        $template = GameTemplate::query()->where('client_protocol', ClientProtocol::Hacksaw)->get()
            ->first(fn (GameTemplate $t) => ($t->bonus_config['hacksaw']['game_key'] ?? null) === $gameKey);
        if ($template !== null) {
            $bc = $template->bonus_config;
            $bc['hacksaw']['not_money'] = $notMoney;
            $template->update(['bonus_config' => $bc]);
        }
        $this->line('  not money: '.($notMoney === [] ? 'none' : implode(', ', $notMoney)));
    }

    protected function bets(array $config): array
    {
        $levels = array_map('intval', (array) $config['auth']['betLevels']);
        sort($levels);
        $options = array_values(array_unique(array_map(fn (int $b) => round($b / 100, 2), $levels)));

        return [$options, count($options).' bet levels '.$options[0].'–'.end($options)
            .(($config['modes'] ?? []) ? ', bonus games '.implode(', ', array_map(fn ($k, $v) => "{$k}×{$v}", array_keys($config['modes']), $config['modes'])) : '')];
    }
}
