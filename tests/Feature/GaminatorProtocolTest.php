<?php

namespace Tests\Feature;

use App\Enums\ClientProtocol;
use App\Models\GameBank;
use App\Models\GameSession;
use App\Models\GameTemplate;
use App\Models\Game;
use App\Models\GaminatorRound;
use App\Models\Shop;
use App\Models\User;
use App\Services\GamePlay\Protocol\GaminatorProtocol;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Gaminator rounds are recorded at 1 cent a line on all lines and served at the
 * player's bet a line and lines; the whole win is paid at the spin, a plain win
 * shown once collected (or doubled), free games banked with their last spin.
 */
class GaminatorProtocolTest extends TestCase
{
    use RefreshDatabase;

    private const array INIT = ['homeURL' => 'javascript:history.back()', 'balance' => 10000, 'coinvalue' => 100, 'fullscreen' => true,
        'serverTime' => 1, 'bets' => '1,2,5,10', 'defaultBetPerLine' => 1, 'defaultLines' => 9, 'paytableMod' => '100,25,5'];

    /** @return array{0: Game, 1: User, 2: GameSession} */
    private function gaminatorGame(): array
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $shop = Shop::create(['name' => 'A', 'slug' => 'a', 'frontend' => 'default', 'currency' => 'EUR',
            'rtp_percent' => 96, 'max_win_multiplier' => 5000, 'player_limit' => 100000]);
        GameBank::create(['shop_id' => $shop->id, 'currency' => 'EUR', 'slots' => 100000]);
        $tpl = GameTemplate::create([
            'code' => 'TestGaminator', 'title' => 'Test Gaminator', 'engine' => 'internal', 'device' => 'both', 'bank_type' => 'slots',
            'client_protocol' => ClientProtocol::Gaminator, 'default_denomination' => 1,
            'bonus_config' => ['gaminator' => ['game_key' => 'tg_classic_html', 'game' => 'tg_classic_html', 'lines' => 9, 'bets' => [1, 2, 5, 10], 'init' => self::INIT]],
        ]);
        $game = Game::create(['shop_id' => $shop->id, 'template_id' => $tpl->id, 'bank_type' => 'slots', 'denomination' => 1,
            'is_visible' => true, 'bet_options' => [0.09, 0.18, 0.45, 0.9], 'rtp_percent' => 96, 'max_win_multiplier' => 5000]);
        $player = User::factory()->create(['shop_id' => $shop->id, 'currency' => 'EUR']);
        $player->assignRole('user');
        $player->wallet->update(['balance' => 100]);
        $session = GameSession::create(['user_id' => $player->id, 'game_id' => $game->id, 'token' => 'gm'.uniqid(), 'is_active' => true]);

        return [$game, $player, $session];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function send(GameSession $s, string $cmd, array $params = []): array
    {
        $q = json_encode(['command' => $cmd, 'params' => (object) $params]);
        $r = $this->get("/gaminator/{$s->token}/spin?params=".rawurlencode((string) $q))->assertOk();

        return (array) json_decode((string) $r->getContent(), true);
    }

    /** @param list<array<string, mixed>> $replies */
    private function round(array $replies): GaminatorRound
    {
        $steps = array_map(fn (array $p) => ['cmd' => 'spin', 'req' => '{}', 'reply' => json_encode(['command' => 'spin', 'params' => $p, 'error' => 0])], $replies);

        return GaminatorRound::create(['game_key' => 'tg_classic_html', 'bet' => 9, 'win' => array_sum(array_column($replies, 'win')),
            'feature' => count($replies) > 1, 'steps' => $steps, 'created_at' => now()]);
    }

    /** A plain win: line 2 pays 5, line 8 pays 10, a scatter 18 (2 × the total bet). */
    private function plain(): GaminatorRound
    {
        return $this->round([['betlines' => 9, 'coinsperline' => 1, 'field' => '1,2,3,4,5,6,7,8,9,10,1,2,3,4,5', 'win' => 33, 'balance' => 9991,
            'linesDetail' => ['line2' => ['symbols' => '1,2,3', 'win' => '5'], 'line8' => ['symbols' => '6,7,8', 'win' => '10']],
            'scatterWin' => '18', 'scatters' => '1,12,8']]);
    }

    public function test_init_carries_our_balance_in_cents(): void
    {
        [, , $s] = $this->gaminatorGame();
        $r = $this->send($s, 'init');
        $this->assertSame(0, $r['error']);
        $this->assertSame(10000, $r['params']['balance']);
        $this->assertSame('1,2,5,10', $r['params']['bets']);
        $this->assertSame(9, $r['params']['defaultLines']);
    }

    public function test_a_plain_win_is_paid_at_the_spin_scaled_and_shown_once_collected(): void
    {
        [, $player, $s] = $this->gaminatorGame();
        Cache::put('gaminator:force:tg_classic_html', $this->plain()->id, 60);
        $this->send($s, 'init');

        // 5 cents a line on 3 lines: line 2 kept (25), line 8 dropped, scatter 18 × 3/9 × 5 = 30 → 55 cents
        $r = $this->send($s, 'spin', ['betlines' => 3, 'coinsperline' => 5])['params'];
        $this->assertSame(55, $r['win']);
        $this->assertSame(['line2'], array_keys($r['linesDetail']));
        $this->assertSame('25', $r['linesDetail']['line2']['win']);
        $this->assertSame('30', $r['scatterWin']);
        $this->assertSame(10000 - 15, $r['balance']);                                  // the win not shown yet
        $this->assertEqualsWithDelta(100 - 0.15 + 0.55, (float) $player->wallet->fresh()->balance, 0.001);   // but paid
        $this->assertSame(10000 - 15 + 55, $this->send($s, 'collect')['params']['balance']);
    }

    public function test_free_games_are_the_next_spins_without_a_stake_and_bank_with_the_last(): void
    {
        [, $player, $s] = $this->gaminatorGame();
        $round = $this->round([
            ['betlines' => 9, 'coinsperline' => 1, 'field' => 'x', 'win' => 48, 'balance' => 9991, 'freespins' => 2, 'freespins_win' => 48,
                'freespins_left' => 2, 'freespins_played' => 0, 'special' => 4, 'scatterWin' => '18', 'scatters' => '1,12,8',
                'linesDetail' => ['line8' => ['symbols' => '1,2,8', 'win' => '5'], 'line9' => ['symbols' => '11,12,8,4', 'win' => '25']]],
            ['betlines' => 9, 'coinsperline' => 1, 'field' => 'x', 'win' => 360, 'balance' => 9991, 'freespins_win' => 408, 'freespins_left' => 1,
                'freespins_played' => 1, 'special' => 4, 'fillReels' => '1,2,3', 'reelsLinesWin' => '360',
                'reelsLines' => array_combine(array_map(fn ($i) => "line{$i}", range(1, 9)), array_fill(0, 9, ['symbols' => '1,2,3']))],
            ['betlines' => 9, 'coinsperline' => 1, 'field' => 'x', 'win' => 0, 'balance' => 10399, 'freespins_win' => 408, 'freespins_played' => 2, 'linesDetail' => 0],
        ]);
        Cache::put('gaminator:force:tg_classic_html', $round->id, 60);
        $this->send($s, 'init');

        // 1 cent a line on 9 lines: the whole 408 paid at the trigger
        $a = $this->send($s, 'spin', ['betlines' => 9, 'coinsperline' => 1])['params'];
        $this->assertSame(2, $a['freespins_left']);
        $this->assertSame(10000 - 9, $a['balance']);
        $this->assertEqualsWithDelta(100 - 0.09 + 4.08, (float) $player->wallet->fresh()->balance, 0.001);
        $b = $this->send($s, 'spin', ['betlines' => 9, 'coinsperline' => 1])['params'];
        $this->assertSame(360, $b['win']);
        $this->assertSame(408, $b['freespins_win']);
        $this->assertSame(10000 - 9, $b['balance']);                                   // no stake for a free game
        $c = $this->send($s, 'spin', ['betlines' => 9, 'coinsperline' => 1])['params'];
        $this->assertSame(10000 - 9 + 408, $c['balance']);                             // banked with the last
        $this->assertEqualsWithDelta(100 - 0.09 + 4.08, (float) $player->wallet->fresh()->balance, 0.001);

        // on 3 lines the expanding symbol pays 3 of its 9 lines
        [$three, $total] = GaminatorProtocol::onLines(array_map(fn ($st) => json_decode($st['reply'], true)['params'], $round->steps), 3, 9);
        $this->assertSame('120', $three[1]['reelsLinesWin']);
        $this->assertSame(6 + 120, $total);   // trigger: scatter 18 × 3/9 (line 8, 9 dropped)
    }

    public function test_double_doubles_or_loses_the_win_not_yet_collected(): void
    {
        [$game, $player, $s] = $this->gaminatorGame();
        foreach ([true, false] as $wins) {
            Cache::put('gaminator:force:tg_classic_html', $this->plain()->id, 60);
            $this->send($s, 'init');
            $before = (float) $player->wallet->fresh()->balance;
            $this->send($s, 'spin', ['betlines' => 9, 'coinsperline' => 1]);   // 33 cents
            $this->mock(\App\Services\GamePlay\Engine\SlotEngine::class, fn ($m) => $m->shouldReceive('gamble')
                ->andReturn(['won' => $wins, 'before' => 0.33, 'after' => $wins ? 0.66 : 0.0, 'delta' => $wins ? 0.33 : -0.33]));
            $d = $this->send($s, 'double')['params'];
            $this->assertSame($wins ? 66 : 0, $d['win']);
            $after = $before - 0.09 + ($wins ? 0.66 : 0.0);
            $this->assertEqualsWithDelta($after, (float) $player->wallet->fresh()->balance, 0.001);
            $this->assertSame((int) round(($after - ($wins ? 0.66 : 0)) * 100), $d['balance']);
            $this->assertSame((int) round($after * 100), $this->send($s, 'collect')['params']['balance']);
            $this->assertSame(1, $this->send($s, 'double')['error']);   // nothing left to double
        }
    }

    public function test_a_bet_off_the_menu_or_over_the_balance_is_refused(): void
    {
        [, $player, $s] = $this->gaminatorGame();
        $this->plain();
        $this->send($s, 'init');
        $this->assertSame(1, $this->send($s, 'spin', ['betlines' => 9, 'coinsperline' => 3])['error']);
        $this->assertSame(1, $this->send($s, 'spin', ['betlines' => 10, 'coinsperline' => 1])['error']);
        $player->wallet->update(['balance' => 0.05]);
        $this->assertSame(1, $this->send($s, 'spin', ['betlines' => 9, 'coinsperline' => 1])['error']);
        $this->assertEqualsWithDelta(0.05, (float) $player->wallet->fresh()->balance, 0.001);
    }
}
