<?php

namespace App\Console\Commands\Wmg;

use App\Console\Commands\Kkm\FetchBetboyRecordedGame;
use App\Enums\ClientProtocol;
use App\Models\WmgRound;
use App\Services\GamePlay\NetEnt\BetboySite;
use App\Services\GamePlay\Wmg\WmgLibrary;
use App\Services\GamePlay\Wmg\WmgMath;
use App\Services\GamePlay\Wmg\WmgMirror;
use RuntimeException;

/**
 * Import a WMG slot from the Betboy lobby (see FetchBetboyRecordedGame): its client,
 * its maths (reel bands, lines, prize table — read off the client, checked against the
 * recorded replies) and its outcome library.
 *
 *   php artisan wmg:fetch cashbunny_wmg
 *   php artisan wmg:fetch --all
 */
class FetchWmgGameCommand extends FetchBetboyRecordedGame
{
    protected $description = 'Import a WMG slot from the Betboy lobby: mirror its client, read its maths, record its outcome library';

    public function __construct()
    {
        $this->signature = 'wmg:fetch {game? : Betboy game id or name (cashbunny_wmg, "Cash Bunny")}'.self::commonOptions();
        parent::__construct();
    }

    protected function provider(): string
    {
        return 'WMG';
    }

    protected function protocol(): ClientProtocol
    {
        return ClientProtocol::Wmg;
    }

    protected function key(): string
    {
        return 'wmg';
    }

    protected function library(): WmgLibrary
    {
        return app(WmgLibrary::class);
    }

    protected function capture(BetboySite $betboy, string $gameKey): array
    {
        // the launch page a recording session kept (wmg:sample) — else a launch of its own
        $file = WmgSampleCommand::pageFile($gameKey);
        if (is_file($file)) {
            $page = (string) file_get_contents($file);
        } else {
            $client = WmgSampleCommand::open($betboy, $gameKey);
            $page = $client->page;
        }

        return ['page' => $page, 'config' => ['stake' => 25, 'hands' => str_contains($page, 'prefStakePerHand')]];
    }

    protected function mirror(string $page, string $dir, callable $progress, array $config = []): array
    {
        $m = app(WmgMirror::class)->mirror($page, $dir, $progress);
        $math = WmgMath::fromClient($dir);
        // the stakes its BetModel offers (cents): the family's, 5 or 6 of them
        $js = (string) @file_get_contents("{$dir}/js/models/BetModel.js") ?: (string) @file_get_contents("{$dir}/js/main.js");
        if (! preg_match('/(?:\bt|\bSn)\s*=\s*\[(25(?:,\s*\d+)+)\]/', $js, $s)) {
            throw new RuntimeException("{$m['game']}: no stake list in the client");
        }
        $stakes = array_map('intval', explode(',', $s[1]));
        if ($stakes !== array_slice(WmgMath::STAKES, 0, count($stakes))) {
            throw new RuntimeException("{$m['game']}: stakes ".implode(',', $stakes).' are not the family\'s');
        }
        $m['config'] = ['math' => $math->toConfig(), 'stakes' => count($stakes)];

        return $m;
    }

    protected function bets(array $config): array
    {
        $n = (int) ($config['stakes'] ?? 5);
        $options = array_map(fn (int $c) => $c / 100, array_slice(WmgMath::STAKES, 0, $n));

        return [$options, "{$n} stakes".(($config['hands'] ?? false) ? ' per hand, 1–4 hands' : '').', recorded at 25 cents'];
    }

    /** Check the maths read off the client against every recorded reply Betboy's server didn't steer. */
    protected function afterLibrary(string $gameKey, array $config): void
    {
        $math = WmgMath::fromConfig((array) $config['math']);
        [$checked, $bad] = self::verify($math, $gameKey);
        if ($bad !== []) {
            throw new RuntimeException("{$gameKey}: the prize table disagrees with {$bad[0]} of {$checked} recorded replies, e.g. ".implode(' | ', array_slice($bad, 1, 3)));
        }
        $this->info("Maths checked against {$checked} recorded spin replies — all agree");
    }

    /**
     * @return array{0: int, 1: list<int|string>} replies checked, and [count, examples…] of the ones that disagree
     */
    public static function verify(WmgMath $math, string $gameKey): array
    {
        $checked = $badCount = 0;
        $examples = [];
        WmgRound::query()->where('game_key', $gameKey)->orderBy('id')->chunk(500, function ($rounds) use ($math, &$checked, &$badCount, &$examples) {
            foreach ($rounds as $round) {
                foreach ($round->steps as $step) {
                    if ($step['cmd'] !== 'start1' && $step['cmd'] !== 'start2') {
                        continue;
                    }
                    $r = (array) json_decode((string) $step['reply'], true);
                    if (($r['FPL'] ?? false) === true) {
                        continue;   // steered by Betboy's server: served as recorded
                    }
                    $stake = (int) $r['BET'] / max(1, (int) ($r['NHD'] ?? 1));
                    $stops = array_map('intval', array_slice(explode(',', (string) $r['RNR']), 0, 5));
                    $got = array_map(fn ($w) => "{$w['line']}:{$w['count']}:{$w['win']}", $math->lineWins($stops, (int) $stake));
                    sort($got);
                    $want = [];
                    if (trim((string) $r['WLN']) !== '') {
                        foreach (explode(',', (string) $r['WLN']) as $i => $line) {
                            $want[] = $line.':'.explode(',', (string) $r['WSL'])[$i].':'.explode(',', (string) $r['WLV'])[$i];
                        }
                    }
                    sort($want);
                    $nsh = $math->scatters($stops);
                    $wantNsh = (int) explode(',', (string) $r['NSH'])[0];
                    $gotNsh = $step['cmd'] === 'start2' && $nsh >= 3 ? $nsh : 0;
                    $checked++;
                    if ($got !== $want || $gotNsh !== $wantNsh) {
                        $badCount++;
                        if (count($examples) < 3) {
                            $examples[] = "#{$round->id} {$step['cmd']} RNR {$r['RNR']}: ".implode(' ', $want)." nsh {$wantNsh}, the table makes it ".implode(' ', $got)." nsh {$gotNsh}";
                        }
                    }
                }
            }
        });

        return [$checked, $badCount > 0 ? [$badCount, ...$examples] : []];
    }
}
