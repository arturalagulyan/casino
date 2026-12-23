<?php

namespace App\Console\Commands\Relax;

use App\Console\Commands\Kkm\FetchBetboyRecordedGame;
use App\Enums\ClientProtocol;
use App\Models\GameTemplate;
use App\Models\RelaxRound;
use App\Services\GamePlay\NetEnt\BetboySite;
use App\Services\GamePlay\Protocol\RelaxProtocol;
use App\Services\GamePlay\Relax\RelaxLibrary;
use App\Services\GamePlay\Relax\RelaxLiveClient;
use App\Services\GamePlay\Relax\RelaxMirror;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Import a Relax Gaming slot from the Betboy lobby (see FetchBetboyRecordedGame):
 * the plain spin's library, one per bought feature (mode `buy`, or each of the
 * feature's modes), and the game's money fields, told by a calibration sample
 * recorded at a higher bet (mode `~cal`, never served).
 *
 *   php artisan relax:fetch moneytrain2_rg
 *   php artisan relax:fetch --all
 */
class FetchRelaxGameCommand extends FetchBetboyRecordedGame
{
    protected $description = 'Import a Relax slot from the Betboy lobby: mirror its client, capture its setup, record its outcome library';

    /** The calibration bet, × the smallest; its rounds. */
    private const int FACTOR = 5;

    private const int CALIBRATION_ROUNDS = 400;

    public function __construct()
    {
        $this->signature = 'relax:fetch {game? : Betboy game id or name (moneytrain2_rg, "Money Train 2")}'.self::commonOptions().'
        {--extra=* : A file the client loads that the mirror missed (client-root relative; kept for later imports)}
        {--no-calibration : Keep the money fields found before (no calibration sample)}';
        parent::__construct();
    }

    protected function provider(): string
    {
        return 'Relax';
    }

    /** Betboy's lobby category is "relax_gaming", not the provider name's slug. */
    protected function categoryRef(): string
    {
        return 'betboy:relax_gaming';
    }

    protected function protocol(): ClientProtocol
    {
        return ClientProtocol::Relax;
    }

    protected function key(): string
    {
        return 'relax';
    }

    protected function library(): RelaxLibrary
    {
        return app(RelaxLibrary::class);
    }

    /** Where a capture's scripts are kept for the mirror (and --reuse-init). */
    public static function setupFile(string $gameKey): string
    {
        return storage_path("app/game-fetch/.relax-setup/{$gameKey}.json");
    }

    protected function capture(BetboySite $betboy, string $gameKey): array
    {
        $client = RelaxSampleCommand::open($betboy, $gameKey);
        RelaxSampleCommand::keep($gameKey, '', $client->round());
        File::ensureDirectoryExists(dirname(self::setupFile($gameKey)));
        File::put(self::setupFile($gameKey), (string) json_encode(['config_js' => $client->configJs, 'client_config' => $client->clientConfig,
            'translation' => $client->translation, 'game_id' => $client->gameId, 'host' => $client->host], JSON_UNESCAPED_SLASHES));
        $login = $client->login;
        unset($login['sid'], $login['stats']);
        // (a client without a buy button — Temple Tumble — never buys, whatever the config says)
        $modes = preg_match('#buyFeature[:=]!0#', (string) RelaxSampleCommand::bundle($client)) ? RelaxLiveClient::buyModes($login) : [];

        return ['page' => $client->page, 'config' => [
            'game_id' => $client->gameId, 'bet' => $client->bet(), 'stake' => $client->bet(), 'login' => $login,
            'mode_field' => $client->modeField,
            // a bought feature's price, in bets
            'modes' => $modes,
            'modes_recorded' => array_map('strval', array_keys($modes)),
        ]];
    }

    protected function mirror(string $page, string $dir, callable $progress, array $config = []): array
    {
        $file = self::setupFile((string) $config['game_key']);
        if (! is_file($file)) {
            throw new RuntimeException("No captured setup for {$config['game_key']} ({$file}) — run without --reuse-init");
        }
        $setup = (array) json_decode((string) File::get($file), true);
        $extra = array_values(array_unique([...(array) ($config['extra_files'] ?? []), ...(array) $this->option('extra')]));

        return app(RelaxMirror::class)->mirror($page, $setup + ['extra_files' => $extra], $dir, $progress)
            + ['config' => ['extra_files' => $extra]];
    }

    protected function modes(array $config): array
    {
        return ['', ...array_map('strval', array_keys((array) ($config['modes'] ?? [])))];
    }

    /** Bought features: fewer (a demo session affords few at 20–500 bets each). */
    protected function modeRounds(int $rounds): int
    {
        return (int) ceil($rounds / 15);
    }

    /** The dearest (Dead Riders Trail's 250×, Money Train 3's 500×: two a session) fewer still. */
    protected function modeTarget(string $mode, array $config, int $rounds): int
    {
        $price = max(1, (int) ($config['modes'][$mode] ?? 100));

        return $price <= 100 ? $this->modeRounds($rounds) : max(60, (int) ceil($this->modeRounds($rounds) * 100 / $price));
    }

    /**
     * The money fields of the game's replies: a calibration sample at FACTOR × the
     * smallest bet (base spins, and a few bought features the demo balance
     * affords), compared with the library ({@see RelaxProtocol::classify}).
     */
    protected function afterLibrary(string $gameKey, array $config): void
    {
        if ($this->option('no-calibration')) {
            return;
        }
        $bet = (int) $config['bet'];
        $levels = array_map('intval', (array) $config['login']['limits']['legalBets']);
        $calBet = $bet * self::FACTOR;
        if (! in_array($calBet, $levels, true)) {
            $this->warn("  no bet level {$calBet}: money fields not calibrated");

            return;
        }
        $runs = ['' => self::CALIBRATION_ROUNDS];
        foreach ((array) ($config['modes'] ?? []) as $mode => $price) {
            if ($calBet * $price <= 5000) {   // two per demo session at least
                $runs[(string) $mode] = 6;
            }
        }
        foreach ($runs as $mode => $want) {
            $calMode = '~cal'.($mode !== '' ? ":{$mode}" : '');
            $have = RelaxRound::query()->where('game_key', $gameKey)->where('mode', $calMode)->count();
            if ($have < $want) {
                $this->line("  calibrating at {$calBet}".($mode !== '' ? " ({$mode})" : '').': '.($want - $have).' rounds…');
                $this->call('relax:sample', array_filter(['game' => $gameKey, '--rounds' => $want - $have, '--mode' => $mode ?: null,
                    '--calibrate' => $calBet, '--betboy-token' => $this->option('betboy-token')], fn ($v) => $v !== null));
            }
        }
        $low = RelaxRound::query()->where('game_key', $gameKey)->where('mode', 'not like', '~%')->orderBy('id')->limit(3000)->get();
        $high = RelaxRound::query()->where('game_key', $gameKey)->where('mode', 'like', '~cal%')->get();
        ['money' => $money, 'doubtful' => $doubtful] = RelaxProtocol::classify($low, $high, self::FACTOR);
        $template = GameTemplate::query()->where('client_protocol', ClientProtocol::Relax)->get()
            ->first(fn (GameTemplate $t) => ($t->bonus_config['relax']['game_key'] ?? null) === $gameKey);
        if ($template !== null) {
            $bc = $template->bonus_config;
            // a check's corrections: money_extra / money_not (paths)
            $bc['relax']['money'] = array_values(array_diff(array_unique([...$money, ...(array) ($bc['relax']['money_extra'] ?? [])]), (array) ($bc['relax']['money_not'] ?? [])));
            $template->update(['bonus_config' => $bc]);
        }
        $this->line('  money fields: '.implode(', ', $money));
        foreach ($doubtful as $p => $why) {
            $this->line("  <fg=yellow>?</> {$p}: {$why}");
        }
    }

    protected function bets(array $config): array
    {
        $levels = array_map('intval', (array) $config['login']['limits']['legalBets']);
        sort($levels);
        $options = array_values(array_unique(array_map(fn (int $b) => round($b / 100, 2), $levels)));

        return [$options, count($options).' bet levels '.$options[0].'–'.end($options)
            .(($config['modes'] ?? []) ? ', bought features '.implode(', ', array_map(fn ($k, $v) => "{$k}×{$v}", array_keys($config['modes']), $config['modes'])) : '')];
    }
}
