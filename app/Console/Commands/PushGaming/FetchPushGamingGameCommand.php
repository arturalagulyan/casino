<?php

namespace App\Console\Commands\PushGaming;

use App\Console\Commands\Kkm\FetchBetboyRecordedGame;
use App\Enums\ClientProtocol;
use App\Models\GameTemplate;
use App\Models\PushGamingRound;
use App\Services\GamePlay\NetEnt\BetboySite;
use App\Services\GamePlay\Protocol\RelaxProtocol;
use App\Services\GamePlay\PushGaming\PushGamingLibrary;
use App\Services\GamePlay\PushGaming\PushGamingMirror;

/**
 * Import a Push Gaming slot from the Betboy lobby (see FetchBetboyRecordedGame):
 * the plain spin's library, one per bought feature or ante bet, and a check of
 * the game's money fields against a sample recorded at a higher bet (mode
 * `~cal`, never served).
 *
 *   php artisan pushgaming:fetch bigbamboo_pg
 *   php artisan pushgaming:fetch --all
 */
class FetchPushGamingGameCommand extends FetchBetboyRecordedGame
{
    protected $description = 'Import a Push Gaming slot from the Betboy lobby: mirror its client, capture its setup, record its outcome library';

    /** The calibration bet, × the smallest; its rounds. */
    private const int FACTOR = 5;

    private const int CALIBRATION_ROUNDS = 200;

    public function __construct()
    {
        $this->signature = 'pushgaming:fetch {game? : Betboy game id or name (bigbamboo_pg, "Big Bamboo")}'.self::commonOptions();
        parent::__construct();
    }

    protected function provider(): string
    {
        return 'Push gaming';
    }

    protected function categoryRef(): string
    {
        return 'betboy:push_gaming';
    }

    protected function protocol(): ClientProtocol
    {
        return ClientProtocol::PushGaming;
    }

    protected function key(): string
    {
        return 'pushgaming';
    }

    protected function library(): PushGamingLibrary
    {
        return app(PushGamingLibrary::class);
    }

    protected function capture(BetboySite $betboy, string $gameKey): array
    {
        $client = PushGamingSampleCommand::open($betboy, $gameKey);
        $setup = $client->setup;
        $setup['latest'] = $client->opening();
        unset($setup['session']['wallet'], $setup['session']['sessionId']);
        $modes = $client->learnModes();
        PushGamingSampleCommand::pool($gameKey, $client);

        return ['page' => $client->page, 'config' => [
            'game_id' => $client->gameId, 'bet' => $client->bet(), 'stake' => $client->bet(), 'setup' => $setup,
            // a bought feature's (an ante bet's) price, in bets
            'modes' => $modes,
            'modes_recorded' => array_map('strval', array_keys($modes)),
        ]];
    }

    protected function mirror(string $page, string $dir, callable $progress, array $config = []): array
    {
        return app(PushGamingMirror::class)->mirror($page, $dir, $progress);
    }

    protected function modes(array $config): array
    {
        // plain spins first (a session or two), then the dearest: what cannot buy that any more buys the cheaper
        $modes = (array) ($config['modes'] ?? []);
        arsort($modes);

        return ['', ...array_map('strval', array_keys($modes))];
    }

    /** An ante bet's spins are played like plain ones; a feature's fewer, the dearer the fewer (a demo affords 100 bets in all). */
    protected function modeTarget(string $mode, array $config, int $rounds): int
    {
        $price = max(1.0, (float) ($config['modes'][$mode] ?? 100));

        return match (true) {
            $price < 5 => (int) ceil($rounds / 2),
            $price <= 100 => (int) ceil($rounds / 50),
            default => max(min(10, $rounds), (int) ceil($rounds / 50 * 100 / $price)),
        };
    }

    /** The money fields the names miss, from the library against a sample at FACTOR × the bet ({@see RelaxProtocol::classify}). */
    protected function afterLibrary(string $gameKey, array $config): void
    {
        $bet = (int) $config['bet'] * self::FACTOR;
        $have = PushGamingRound::query()->where('game_key', $gameKey)->where('mode', '~cal')->count();
        if ($have < self::CALIBRATION_ROUNDS && in_array($bet, array_map('intval', (array) $config['setup']['settings']['allowedBets']), true)) {
            $this->line('  calibrating the money fields…');
            $this->call('pushgaming:sample', array_filter(['game' => $gameKey, '--rounds' => self::CALIBRATION_ROUNDS - $have, '--calibrate' => $bet,
                '--betboy-token' => $this->option('betboy-token')], fn ($v) => $v !== null));
        }
        $rounds = fn (bool $cal) => PushGamingRound::query()->where('game_key', $gameKey)->where('mode', $cal ? 'like' : 'not like', $cal ? '~cal%' : '~%')->orderBy('id')->limit(1500)->get();
        ['money' => $money, 'doubtful' => $doubtful] = RelaxProtocol::classify($rounds(false), $rounds(true), self::FACTOR);
        $template = GameTemplate::query()->where('client_protocol', ClientProtocol::PushGaming)->get()
            ->first(fn (GameTemplate $t) => ($t->bonus_config['pushgaming']['game_key'] ?? null) === $gameKey);
        if ($template !== null) {
            $bc = $template->bonus_config;
            $bc['pushgaming']['money_seen'] = $money;   // for the check: served by name (PushGamingProtocol::MONEY)
            $template->update(['bonus_config' => $bc]);
        }
        PushGamingSampleCommand::leave($gameKey);
        $this->line('  money fields seen: '.implode(', ', $money));
        foreach ($doubtful as $p => $why) {
            $this->line("  <fg=yellow>?</> {$p}: {$why}");
        }
    }

    protected function bets(array $config): array
    {
        $levels = array_map('intval', (array) $config['setup']['settings']['allowedBets']);
        sort($levels);
        $options = array_values(array_unique(array_map(fn (int $b) => round($b / 100, 2), $levels)));

        return [$options, count($options).' bet levels '.$options[0].'–'.end($options)
            .(($config['modes'] ?? []) ? ', features '.implode(', ', array_map(fn ($k, $v) => "{$k}×{$v}", array_keys($config['modes']), $config['modes'])) : '')];
    }
}
