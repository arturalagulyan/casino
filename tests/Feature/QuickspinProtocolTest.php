<?php

namespace Tests\Feature;

use App\Enums\ClientProtocol;
use App\Models\Game;
use App\Models\GameBank;
use App\Models\GameSession;
use App\Models\GameTemplate;
use App\Models\QuickspinRound;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Quickspin rounds are recorded at the smallest legal bet and served × ba / it;
 * the whole win is paid at the first `play`, the balance each reply shows
 * following the recording's (what Betboy still had to credit at that point).
 */
class QuickspinProtocolTest extends TestCase
{
    use RefreshDatabase;

    private const array LOGIN = ['country' => 'N/A', 'lastLogin' => 1, 'savedSettings' => '', 'stats' => ['b' => 10000, 'fm' => 100000, 'currency' => ' ', 'tokens' => 0],
        'config' => ['reelgrids' => [], 'paylines' => [], 'paytable' => []], 'refresh' => ['ended' => true, 'win' => 0, 'ba' => 25],
        'betMultiplier' => 1, 'limits' => ['defaultBet' => 25, 'legalBets' => [25, 50, 125]], 'sid' => 'x'];

    /** @return array{0: Game, 1: User, 2: GameSession} */
    private function quickspinGame(): array
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $shop = Shop::create(['name' => 'A', 'slug' => 'a', 'frontend' => 'default', 'currency' => 'EUR',
            'rtp_percent' => 96, 'max_win_multiplier' => 5000, 'player_limit' => 100000]);
        GameBank::create(['shop_id' => $shop->id, 'currency' => 'EUR', 'slots' => 100000]);
        $tpl = GameTemplate::create([
            'code' => 'TestQuickspin', 'title' => 'Test Quickspin', 'engine' => 'internal', 'device' => 'both', 'bank_type' => 'slots',
            'client_protocol' => ClientProtocol::Quickspin, 'default_denomination' => 1,
            'bonus_config' => ['quickspin' => ['game_key' => 'qso_tg', 'name' => 'Test', 'bet' => 25, 'login' => self::LOGIN, 'params' => []]],
        ]);
        $game = Game::create(['shop_id' => $shop->id, 'template_id' => $tpl->id, 'bank_type' => 'slots', 'denomination' => 1,
            'is_visible' => true, 'bet_options' => [0.25, 0.5, 1.25], 'rtp_percent' => 96, 'max_win_multiplier' => 5000]);
        $player = User::factory()->create(['shop_id' => $shop->id, 'currency' => 'EUR']);
        $player->assignRole('user');
        $player->wallet->update(['balance' => 100]);
        $session = GameSession::create(['user_id' => $player->id, 'game_id' => $game->id, 'token' => 'qs'.uniqid(), 'is_active' => true]);

        return [$game, $player, $session];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function send(GameSession $s, string $path, array $body = []): array
    {
        $r = $this->call('POST', "/quickspin/{$s->token}/engine?{$path}", [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($body))->assertOk();

        return (array) json_decode((string) $r->getContent(), true);
    }

    /** A round at 25: a respin win of 36 (credited at once), then a free spin adding 20 (credited at its end). */
    private function round(): QuickspinRound
    {
        $reply = fn (int $b, int $win, bool $ended) => json_encode(['stats' => ['b' => $b, 'fm' => 100000, 'currency' => ' ', 'tokens' => 0], 'grid' => 'baseGrid',
            'generations' => [['runningTotal' => 0, 'stops' => [1, 2, 3, 4, 5], 'winnings' => $win ? [['normal', 9, $win, [], 'F9', 1]] : [], 'symbols' => []]],
            'ended' => $ended, 'roundType' => 'normal', 'win' => $win, 'ba' => 25]);

        return QuickspinRound::create(['game_key' => 'qso_tg', 'bet' => 25, 'win' => 56, 'feature' => true, 'created_at' => now(), 'steps' => [
            ['cmd' => 'spin', 'req' => '{}', 'reply' => $reply(10011, 36, false)],
            ['cmd' => 'spin', 'req' => '{}', 'reply' => $reply(10031, 56, true)],
        ]]);
    }

    public function test_login_carries_our_balance_and_session(): void
    {
        [, , $s] = $this->quickspinGame();
        $this->assertSame('ok', $this->send($s, '/capi/1.0/casino/token/gettoken')['status']);
        $r = $this->send($s, '/game/rmlogin/');
        $this->assertSame(10000, $r['stats']['b']);
        $this->assertSame($s->token, $r['sid']);
        $this->assertSame([25, 50, 125], $r['limits']['legalBets']);
    }

    public function test_a_round_is_paid_at_once_scaled_and_its_balance_follows_the_recording(): void
    {
        [, $player, $s] = $this->quickspinGame();
        Cache::put('quickspin:force:qso_tg', $this->round()->id, 60);
        $this->send($s, '/game/rmlogin/');

        // ba 50 = × 2: stake 0.50, the round's 56 × 2 = 1.12 paid at once
        $a = $this->send($s, '/game/play/', ['ga' => 'spin', 'ba' => '50']);
        $this->assertFalse($a['ended']);
        $this->assertSame(72, $a['win']);
        $this->assertSame(72, $a['generations'][0]['winnings'][0][2]);
        $this->assertSame(50, $a['ba']);
        $this->assertSame(10000 - 50 + 112 - 40, $a['stats']['b']);                  // the free spin's 20 × 2 not credited yet
        $this->assertEqualsWithDelta(100 - 0.50 + 1.12, (float) $player->wallet->fresh()->balance, 0.001);
        $b = $this->send($s, '/game/play/', ['ga' => 'spin', 'ba' => '50']);
        $this->assertTrue($b['ended']);
        $this->assertSame(112, $b['win']);
        $this->assertSame(10000 - 50 + 112, $b['stats']['b']);
        $this->assertSame('true', $this->send($s, '/game/gamefinished/')['updated']);
        $this->assertEqualsWithDelta(100 - 0.50 + 1.12, (float) $player->wallet->fresh()->balance, 0.001);
    }

    public function test_a_pick_of_another_option_plays_on_a_round_recorded_with_it(): void
    {
        [, $player, $s] = $this->quickspinGame();
        $play = fn (int $b, int $win, bool $ended) => json_encode(['stats' => ['b' => $b, 'fm' => 100000, 'currency' => ' ', 'tokens' => 0], 'grid' => 'g',
            'ended' => $ended, 'roundType' => 'normal', 'win' => $win, 'ba' => 25, 'winnings' => []]);
        // recorded with option 0: the trigger (10, at once), then 30 more — 40; another with option 2: trigger 20, then 200 more — 220
        $mine = QuickspinRound::create(['game_key' => 'qso_tg', 'bet' => 25, 'win' => 40, 'feature' => true, 'created_at' => now(), 'steps' => [
            ['cmd' => 'spin', 'req' => json_encode(['ga' => 'spin', 'ba' => '25']), 'reply' => $play(9985, 10, false)],
            ['cmd' => 'select', 'req' => json_encode(['ga' => 'select', 'option' => 0, 'ba' => '25']), 'reply' => $play(10015, 40, true)],
        ]]);
        QuickspinRound::create(['game_key' => 'qso_tg', 'bet' => 25, 'win' => 220, 'feature' => true, 'created_at' => now(), 'steps' => [
            ['cmd' => 'spin', 'req' => json_encode(['ga' => 'spin', 'ba' => '25']), 'reply' => $play(9995, 20, false)],
            ['cmd' => 'select', 'req' => json_encode(['ga' => 'select', 'option' => 2, 'ba' => '25']), 'reply' => $play(10195, 220, true)],
        ]]);
        Cache::put('quickspin:force:qso_tg', $mine->id, 60);
        $this->send($s, '/game/rmlogin/');
        $this->send($s, '/game/play/', ['ga' => 'spin', 'ba' => '25']);
        $this->assertEqualsWithDelta(100 - 0.25 + 0.40, (float) $player->wallet->fresh()->balance, 0.001);

        // option 2: ours before the pick (10) + theirs after it (220 - 20) = 210
        $r = $this->send($s, '/game/play/', ['ga' => 'select', 'option' => '2', 'ba' => '25']);
        $this->assertTrue($r['ended']);
        $this->assertEqualsWithDelta(100 - 0.25 + 2.10, (float) $player->wallet->fresh()->balance, 0.001);
        $this->assertSame(10000 - 25 + 210, $r['stats']['b']);
    }

    public function test_scaling_leaves_spin_counts_alone(): void
    {
        $r = \App\Services\GamePlay\Protocol\QuickspinProtocol::scale(['win' => 90, 'winnings' => [['scatter', 0, 80, []], ['bonus', 0, 10, []], ['freespins', 0, 8, []],
            ['normal', 3, 10, [], 'F8', 1]], 'bonusRounds' => [['cumulativeWins' => 80, 'winnings' => [['normal', 1, 8, []]]]]], 2);
        $this->assertSame(180, $r['win']);
        $this->assertSame([160, 10, 8, 20], array_column($r['winnings'], 2));
        $this->assertSame(160, $r['bonusRounds'][0]['cumulativeWins']);
        $this->assertSame(16, $r['bonusRounds'][0]['winnings'][0][2]);
    }

    public function test_a_carried_over_meter_is_the_players_own(): void
    {
        [$game, , $s] = $this->quickspinGame();
        $tpl = $game->template;
        $cfg = $tpl->bonus_config;
        $cfg['quickspin']['game_key'] = 'qso_dwarfsgonewild';
        $cfg['quickspin']['login']['refresh']['persistentData'] = [];
        $tpl->update(['bonus_config' => $cfg]);
        $base = fn (int $inc, array $pd) => QuickspinRound::create(['game_key' => 'qso_dwarfsgonewild', 'bet' => 25, 'win' => 0, 'feature' => false, 'created_at' => now(), 'steps' => [
            ['cmd' => 'spin', 'req' => '{}', 'reply' => json_encode(['stats' => ['b' => 9975], 'ended' => true, 'win' => 0, 'ba' => 25, 'meterIncrement' => $inc, 'persistentData' => ['25' => $pd]])]]]);
        $this->send($s, '/game/rmlogin/');

        // Betboy's meter (30 / level 4) is not ours: ours fills from 0 by the increment, per bet
        Cache::put('quickspin:force:qso_dwarfsgonewild', $base(20, ['fsMeter' => 30, 'nFeatures' => 4])->id, 60);
        $this->assertSame(['50' => ['fsMeter' => 20, 'nFeatures' => 1]], $this->send($s, '/game/play/', ['ga' => 'spin', 'ba' => '50'])['persistentData']);
        // past level 1's 27: level 2 with the rest
        Cache::put('quickspin:force:qso_dwarfsgonewild', $base(10, ['fsMeter' => 2, 'nFeatures' => 6])->id, 60);
        $this->assertSame(['50' => ['fsMeter' => 3, 'nFeatures' => 2]], $this->send($s, '/game/play/', ['ga' => 'spin', 'ba' => '50'])['persistentData']);
        $this->assertSame(['50' => ['fsMeter' => 3, 'nFeatures' => 2]], $this->send($s, '/game/rmlogin/')['refresh']['persistentData']);
    }

    public function test_a_bet_off_the_menu_or_over_the_balance_is_refused(): void
    {
        [, $player, $s] = $this->quickspinGame();
        $this->round();
        $this->send($s, '/game/rmlogin/');
        $this->assertArrayHasKey('error', $this->send($s, '/game/play/', ['ga' => 'spin', 'ba' => '30']));
        $player->wallet->update(['balance' => 0.10]);
        $this->assertArrayHasKey('error', $this->send($s, '/game/play/', ['ga' => 'spin', 'ba' => '25']));
        $this->assertEqualsWithDelta(0.10, (float) $player->wallet->fresh()->balance, 0.001);
    }
}
