<?php

namespace Tests\Feature;

use App\Enums\ClientProtocol;
use App\Models\Game;
use App\Models\GameBank;
use App\Models\GameSession;
use App\Models\GameTemplate;
use App\Models\Shop;
use App\Models\User;
use App\Models\WmgRound;
use App\Services\GamePlay\Wmg\WmgMath;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * WMG rounds are recorded at 25 cents on 5 lines with the suggested holds. A player
 * keeping those holds gets the recording; other holds play spin 2 out by the prize
 * table; higher stakes pay the table's entries there and lines 6–10; a bonus is paid
 * when it starts and shown win by win.
 */
class WmgProtocolTest extends TestCase
{
    use RefreshDatabase;

    private const array REELS = [[5, 1, 4, 6, 2, 1, 7, 9, 1, 2, 5, 3, 8, 1, 7, 3, 2, 10, 1, 9, 4, 1, 3, 9, 6], [2, 3, 9, 2, 1, 6, 5, 4, 1, 9, 3, 2, 8, 5, 1, 3, 5, 10, 2, 4, 7, 2, 3, 4, 6],
        [1, 3, 8, 4, 2, 10, 3, 7, 2, 4, 9, 5, 8, 2, 1, 5, 8, 3, 4, 5, 1, 4, 2, 6, 5], [6, 5, 1, 6, 7, 9, 5, 6, 1, 8, 5, 7, 4, 6, 9, 2, 6, 8, 1, 7, 5, 2, 3, 1, 10],
        [3, 4, 1, 6, 2, 1, 7, 4, 6, 1, 4, 3, 1, 10, 2, 3, 5, 6, 3, 4, 8, 6, 8, 1, 9]];

    private const array LINES = [[1, 1, 1, 1, 1], [0, 0, 0, 0, 0], [2, 2, 2, 2, 2], [0, 1, 2, 1, 0], [2, 1, 0, 1, 2], [1, 0, 0, 0, 1], [1, 2, 2, 2, 1], [2, 1, 1, 1, 2], [0, 1, 1, 1, 0], [1, 1, 2, 1, 1]];

    private WmgMath $math;

    protected function setUp(): void
    {
        parent::setUp();
        $this->math = new WmgMath(self::REELS, self::LINES, WmgMath::FAMILY_PRIZES);
    }

    /** @return array{0: Game, 1: User, 2: GameSession} */
    private function wmgGame(): array
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $shop = Shop::create(['name' => 'A', 'slug' => 'a', 'frontend' => 'default', 'currency' => 'EUR',
            'rtp_percent' => 96, 'max_win_multiplier' => 5000, 'player_limit' => 100000]);
        GameBank::create(['shop_id' => $shop->id, 'currency' => 'EUR', 'slots' => 100000]);
        $tpl = GameTemplate::create([
            'code' => 'TestWmg', 'title' => 'Test WMG', 'engine' => 'internal', 'device' => 'both', 'bank_type' => 'slots',
            'client_protocol' => ClientProtocol::Wmg, 'default_denomination' => 1,
            'bonus_config' => ['wmg' => ['game_key' => 'test_wmg', 'game' => 'test_wmg', 'stake' => 25, 'hands' => false, 'stakes' => 5, 'math' => $this->math->toConfig()]],
        ]);
        $game = Game::create(['shop_id' => $shop->id, 'template_id' => $tpl->id, 'bank_type' => 'slots', 'denomination' => 1,
            'is_visible' => true, 'bet_options' => [0.25, 0.5, 1, 2, 4], 'rtp_percent' => 96, 'max_win_multiplier' => 5000]);
        $player = User::factory()->create(['shop_id' => $shop->id, 'currency' => 'EUR']);
        $player->assignRole('user');
        $player->wallet->update(['balance' => 100]);
        $session = GameSession::create(['user_id' => $player->id, 'game_id' => $game->id, 'token' => 'wm'.uniqid(), 'is_active' => true]);

        return [$game, $player, $session];
    }

    /**
     * @param  array<string, mixed>  $msg
     * @return array<string, mixed>
     */
    private function send(GameSession $s, string $type, array $msg = []): array
    {
        $r = $this->call('POST', "/wmg/{$s->token}/engine", [], [], [], ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode(['MTP' => $type, 'MID' => 'x', 'SID' => 'SID', 'PID' => 'PID'] + $msg))->assertOk();

        return (array) json_decode((string) $r->getContent(), true);
    }

    /**
     * Stops whose window pays exactly `$wins` (line => [count, win]) on lines 1–5 at 25 cents and
     * shows no scatters — `$fixed` (reel => stop) kept.
     */
    private function stopsPaying(array $wins, ?callable $also = null, array $fixed = []): array
    {
        for ($i = 0; $i < 200000; $i++) {
            $stops = array_map(fn ($r) => $fixed[$r] ?? random_int(0, 24), range(0, 4));
            $got = [];
            foreach ($this->math->lineWins($stops, 25) as $w) {
                $got[$w['line']] = [$w['count'], $w['win']];
            }
            ksort($got);
            if ($got == $wins && $this->math->scatters($stops) === 0 && ($also === null || $also($stops))) {
                return $stops;
            }
        }
        $this->fail('no such window');
    }

    /** A recorded spin reply for stops (wins as the table pays them, unless given) */
    private function reply(int $phase, array $stops, string $ahd, bool $fpl = false, ?array $wins = null): string
    {
        $wins ??= $this->math->lineWins($stops, 25);

        return (string) json_encode(['MTP' => "WMG_SPIN{$phase}_RESULTS_REPLY", 'PHS' => $phase, 'FPL' => $fpl, 'BET' => 25, 'WLT' => 0, 'LNS' => 5,
            'SNR' => '0,0,0,0,0', 'RNR' => implode(',', $stops), 'AHD' => $ahd, 'HWL' => '0', 'WFH' => (string) array_sum(array_column($wins, 'win')),
            'WLN' => implode(',', array_column($wins, 'line')), 'WSL' => implode(',', array_column($wins, 'count')), 'WLV' => implode(',', array_column($wins, 'win')),
            'NSH' => '0', 'PBN' => 'false']);
    }

    private function record(array $replies, int $win, bool $feature = false): WmgRound
    {
        $steps = [];
        foreach ($replies as $cmd => $reply) {
            $steps[] = ['cmd' => $cmd, 'req' => '{}', 'reply' => $reply];
        }

        return WmgRound::create(['game_key' => 'test_wmg', 'mode' => '', 'bet' => 25, 'win' => $win, 'feature' => $feature, 'steps' => $steps, 'created_at' => now()]);
    }

    public function test_kept_holds_are_served_the_recorded_spin_2(): void
    {
        [, $player, $s] = $this->wmgGame();
        $s1 = $this->stopsPaying([]);
        $s1 = $this->stopsPaying([], null, [0 => 0, 2 => 13]);   // a cherry on the middle row of reels 1 and 3 …
        $s2 = $this->stopsPaying([1 => [3, 50]], null, [0 => 0, 2 => 13]);   // … and on reel 2 after spin 2
        Cache::put('wmg:force:test_wmg', $this->record(['start1' => $this->reply(1, $s1, 'H,NH,H,NH,NH'), 'start2' => $this->reply(2, $s2, 'H,NH,H,NH,NH')], 50)->id, 60);

        $r1 = $this->send($s, 'WMG_GAME_START1_REQUEST', ['BET' => '25', 'LNS' => '5', 'RNR' => '0,0,0,0,0', 'PHS' => '1']);
        $this->assertSame('WMG_SPIN1_RESULTS_REPLY', $r1['MTP']);
        $this->assertSame(implode(',', $s1), $r1['RNR']);
        $this->assertSame('H,NH,H,NH,NH', $r1['AHD']);
        $this->assertSame(9975, $r1['WLT']);
        $this->assertSame('spin2ORbonus', $this->send($s, 'WMG_SPIN1_PHASE_COMPLETE')['NST']);

        $r2 = $this->send($s, 'WMG_GAME_START2_REQUEST', ['BET' => '25', 'HLD' => 'H,NH,H,NH,NH', 'PHS' => '2']);
        $this->assertSame(implode(',', $s2), $r2['RNR']);
        $this->assertSame(implode(',', $s1), $r2['SNR']);
        $this->assertSame('1', $r2['WLN']);
        $this->assertSame('50', $r2['WLV']);
        $this->assertSame(10025, $r2['WLT']);
        $this->assertEqualsWithDelta(100.25, (float) $player->wallet->fresh()->balance, 0.001);
    }

    public function test_own_holds_keep_their_reels_and_are_paid_by_the_table(): void
    {
        [, $player, $s] = $this->wmgGame();
        $s1 = $this->stopsPaying([]);
        $s2 = $this->stopsPaying([], null, [0 => $s1[0], 2 => $s1[2]]);
        Cache::put('wmg:force:test_wmg', $this->record(['start1' => $this->reply(1, $s1, 'H,NH,H,NH,NH'), 'start2' => $this->reply(2, $s2, 'H,NH,H,NH,NH')], 0)->id, 60);
        $this->send($s, 'WMG_GAME_START1_REQUEST', ['BET' => '25', 'RNR' => '0,0,0,0,0']);

        $r2 = $this->send($s, 'WMG_GAME_START2_REQUEST', ['BET' => '25', 'HLD' => 'NH,H,NH,NH,H']);
        $stops = array_map('intval', explode(',', $r2['RNR']));
        $this->assertSame($s1[1], $stops[1]);            // the player's holds
        $this->assertSame($s1[4], $stops[4]);
        $this->assertSame($s2[3], $stops[3]);            // respun by the recording too: its stop
        $wins = $this->math->lineWins($stops, 25);
        $this->assertSame(implode(',', array_column($wins, 'line')), (string) $r2['WLN']);
        $win = array_sum(array_column($wins, 'win'));
        $this->assertSame((string) $win, (string) $r2['WFH']);
        $this->assertSame(9975 + $win, $r2['WLT']);
        $this->assertEqualsWithDelta((9975 + $win) / 100, (float) $player->wallet->fresh()->balance, 0.001);
    }

    public function test_a_higher_stake_pays_the_table_there_and_lines_6_to_10(): void
    {
        [, $player, $s] = $this->wmgGame();
        // spin 1 wins line 1 (recorded) and, at 200 cents, something on lines 6–10 as well
        $s1 = $this->stopsPaying([1 => [3, 50]], fn ($st) => count($this->math->lineWins($st, 200, 6)) > 0);
        Cache::put('wmg:force:test_wmg', $this->record(['start1' => $this->reply(1, $s1, '')], 50)->id, 60);

        $r1 = $this->send($s, 'WMG_GAME_START1_REQUEST', ['BET' => '200', 'RNR' => '0,0,0,0,0']);
        $expect = $this->math->lineWins($s1, 200);
        $win = array_sum(array_column($expect, 'win'));
        $this->assertSame(10, $r1['LNS']);
        $this->assertSame((string) $win, (string) $r1['WFH']);
        $this->assertSame(count($expect), count(explode(',', (string) $r1['WLN'])));
        $this->assertSame(10000 - 200 + $win, $r1['WLT']);
        $this->assertEqualsWithDelta((9800 + $win) / 100, (float) $player->wallet->fresh()->balance, 0.001);
    }

    public function test_a_spin_1_betboy_withheld_pays_nothing_and_goes_to_spin_2(): void
    {
        [, $player, $s] = $this->wmgGame();
        $s1 = $this->stopsPaying([1 => [3, 50]]);
        $s2 = $this->stopsPaying([], null, [0 => $s1[0]]);
        Cache::put('wmg:force:test_wmg', $this->record(['start1' => $this->reply(1, $s1, 'H,NH,NH,NH,NH', true, []), 'start2' => $this->reply(2, $s2, 'H,NH,NH,NH,NH')], 0)->id, 60);

        $r1 = $this->send($s, 'WMG_GAME_START1_REQUEST', ['BET' => '25', 'RNR' => '0,0,0,0,0']);
        $this->assertSame('', $r1['WLN']);
        $this->assertSame(9975, $r1['WLT']);
        $this->assertFalse($r1['FPL']);
        $r2 = $this->send($s, 'WMG_GAME_START2_REQUEST', ['BET' => '25', 'HLD' => 'H,NH,NH,NH,NH']);
        $this->assertSame(implode(',', $s2), $r2['RNR']);
        $this->assertEqualsWithDelta(99.75, (float) $player->wallet->fresh()->balance, 0.001);
    }

    public function test_the_bonus_is_paid_when_it_starts_and_shown_win_by_win(): void
    {
        [, $player, $s] = $this->wmgGame();
        // a Cash Bunny round recorded on Betboy: spin 2 shows three rabbits, the pick wins 50
        $steps = json_decode((string) file_get_contents(base_path('tests/Fixtures/wmg-cashbunny-bonus-round.json')), true);
        $round = WmgRound::create(['game_key' => 'test_wmg', 'mode' => '', 'bet' => 25, 'win' => 50, 'feature' => true, 'steps' => $steps, 'created_at' => now()]);
        Cache::put('wmg:force:test_wmg', $round->id, 60);
        $hold = json_decode($steps[0]['reply'], true)['AHD'];

        $this->send($s, 'WMG_GAME_START1_REQUEST', ['BET' => '50', 'RNR' => '0,0,0,0,0']);
        $r2 = $this->send($s, 'WMG_GAME_START2_REQUEST', ['BET' => '50', 'HLD' => $hold]);
        $this->assertSame('true', $r2['PBN']);
        $this->assertSame(9950, $r2['WLT']);

        $g = $this->send($s, 'WMG_BONUS_GET_RESULTS_REQUEST', ['NSH' => '3']);
        $this->assertSame('WMG_BONUS_GET_RESULTS_REPLY', $g['MTP']);
        $this->assertSame(100, $g['PZB']);                // × 2: the stake is 50
        $this->assertSame(9950, $g['WLT']);              // the win not shown yet…
        $this->assertEqualsWithDelta(100.50, (float) $player->wallet->fresh()->balance, 0.001);   // …but paid

        $sel = $this->send($s, 'WMG_PLAY_BONUS_SELECTION_REQ', ['CKD' => '4', 'NCK' => '3']);
        $this->assertSame(4, $sel['CKD']);
        $this->assertSame(100, $sel['WIN']);
        $this->assertSame(10050, $sel['WLT']);
        $end = $this->send($s, 'WMG_BONUS_PHASE_COMPLETE');
        $this->assertSame('idle', $end['NST']);
        $this->assertSame(10050, $end['WLT']);
    }

    public function test_a_stake_the_client_does_not_offer_is_refused(): void
    {
        [, $player, $s] = $this->wmgGame();
        $r = $this->send($s, 'WMG_GAME_START1_REQUEST', ['BET' => '30', 'RNR' => '0,0,0,0,0']);
        $this->assertSame('0005', $r['ERS']);
        $this->assertEqualsWithDelta(100.0, (float) $player->wallet->fresh()->balance, 0.001);
    }
}
