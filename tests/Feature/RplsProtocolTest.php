<?php

namespace Tests\Feature;

use App\Enums\ClientProtocol;
use App\Models\Game;
use App\Models\GameBank;
use App\Models\GameSession;
use App\Models\GameTemplate;
use App\Models\RplsRound;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * rpls rounds (free games in the one `get` reply) are recorded at bet 1 and served
 * × the bet: the whole win paid at once, credits shown without it until taken;
 * double / quad gamble it.
 */
class RplsProtocolTest extends TestCase
{
    use RefreshDatabase;

    private const array INIT = ['spin' => null, 'message' => [], 'free_spin' => null, 'extra' => ['total_win' => 0, 'subgame' => 0, 'spin_id' => null,
        'line' => 25, 'game' => 'ar_p', 'double_step' => 0, 'dkf' => 1, 'dealer_card' => null, 'bet' => 1], 'currency' => 'NAN', 'credits' => 10000, 'bets' => null, 'balance' => 10000];

    /** @return array{0: Game, 1: User, 2: GameSession} */
    private function rplsGame(): array
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $shop = Shop::create(['name' => 'A', 'slug' => 'a', 'frontend' => 'default', 'currency' => 'EUR',
            'rtp_percent' => 96, 'max_win_multiplier' => 5000, 'player_limit' => 100000]);
        GameBank::create(['shop_id' => $shop->id, 'currency' => 'EUR', 'slots' => 100000]);
        $tpl = GameTemplate::create([
            'code' => 'TestRpls', 'title' => 'Test rpls', 'engine' => 'internal', 'device' => 'both', 'bank_type' => 'slots',
            'client_protocol' => ClientProtocol::Rpls, 'default_denomination' => 1,
            'bonus_config' => ['rpls' => ['game_key' => 'tg', 'name' => 'Test', 'game' => 'ar_p', 'cost' => 25, 'lines' => 25, 'bets' => [1, 2, 5], 'init' => self::INIT]],
        ]);
        $game = Game::create(['shop_id' => $shop->id, 'template_id' => $tpl->id, 'bank_type' => 'slots', 'denomination' => 1,
            'is_visible' => true, 'bet_options' => [0.25, 0.5, 1.25], 'rtp_percent' => 96, 'max_win_multiplier' => 5000]);
        $player = User::factory()->create(['shop_id' => $shop->id, 'currency' => 'EUR']);
        $player->assignRole('user');
        $player->wallet->update(['balance' => 100]);
        $session = GameSession::create(['user_id' => $player->id, 'game_id' => $game->id, 'token' => 'rp'.uniqid(), 'is_active' => true]);

        return [$game, $player, $session];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function send(GameSession $s, string $action, array $body = []): array
    {
        $r = $this->call('POST', "/rpls/{$s->token}/ah/spin.php?action={$action}", [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            (string) json_encode(['device_uuid' => 'x', 'dkf' => 1, 'game' => 'ar_p', 'session' => 'x'] + $body))->assertOk();

        return (array) json_decode((string) $r->getContent(), true);
    }

    /** A round at bet 1: a line win of 125, free games 100 + 600 — 825 in all. */
    private function round(): RplsRound
    {
        $spin = ['win_scatters' => [], 'win_other' => [], 'win_lines' => [['line' => 0, 'win' => 125, 'symbol' => 11, 'matrix' => [0, 5, 8], 'count' => 3]],
            'win' => 125, 'total_win' => 825, 'reels' => [1, 2, 3], 'freegames' => [
                ['win_lines' => [['line' => 0, 'win' => 100, 'symbol' => 8, 'matrix' => [2, 5, 8], 'count' => 3]], 'win' => 100, 'total_win' => 100, 'reels' => [1], 'freegames' => []],
                ['win_lines' => [['line' => 0, 'win' => 600, 'symbol' => 10, 'matrix' => [2, 5, 6], 'count' => 5]], 'win' => 600, 'total_win' => 600, 'reels' => [2], 'freegames' => []],
            ], 'extra' => [], 'event' => '', 'bonus1' => null];
        $reply = ['result' => ['spin' => $spin, 'message' => [], 'free_spin' => null, 'extra' => ['total_win' => 825, 'spin_id' => 7, 'line' => 25, 'bet' => 1],
            'currency' => 'NAN', 'credits' => 9975, 'balance' => 9975], 'error' => null, 'code' => 200];

        return RplsRound::create(['game_key' => 'tg', 'bet' => 25, 'win' => 825, 'feature' => true, 'created_at' => now(),
            'steps' => [['cmd' => 'get', 'req' => '{}', 'reply' => json_encode($reply)]]]);
    }

    public function test_a_round_is_paid_at_once_scaled_and_shown_once_taken(): void
    {
        [, $player, $s] = $this->rplsGame();
        $this->assertSame(10000, $this->send($s, 'init')['result']['credits']);
        Cache::put('rpls:force:tg', $this->round()->id, 60);

        // bet 2: stake 0.50, the round's 825 × 2 = 16.50 paid at once
        $r = $this->send($s, 'get', ['line' => 25, 'bet' => 2, 'full' => true])['result'];
        $this->assertSame(1650, $r['spin']['total_win']);
        $this->assertSame(250, $r['spin']['win_lines'][0]['win']);
        $this->assertSame(1200, $r['spin']['freegames'][1]['win']);
        $this->assertSame(10000 - 50, $r['credits']);                                 // not taken yet
        $this->assertEqualsWithDelta(100 - 0.50 + 16.50, (float) $player->wallet->fresh()->balance, 0.001);
        $this->assertSame(10000 - 50 + 1650, $this->send($s, 'take', ['line' => 25, 'bet' => 2])['result']['credits']);
    }

    public function test_double_and_quad_gamble_the_win_not_taken(): void
    {
        [, $player, $s] = $this->rplsGame();
        foreach ([['double', true, 1650], ['double', false, 0], ['quad', true, 3300]] as [$action, $wins, $after]) {
            Cache::put('rpls:force:tg', $this->round()->id, 60);
            $before = (float) $player->wallet->fresh()->balance;
            $this->send($s, 'get', ['line' => 25, 'bet' => 1, 'full' => true]);   // 8.25
            $this->mock(\App\Services\GamePlay\Engine\SlotEngine::class, fn ($m) => $m->shouldReceive('gamble')->andReturn(['won' => $wins]));
            $r = $this->send($s, $action, ['line' => 25, 'bet' => 0.1])['result'];
            $this->assertSame($after, $r['extra']['total_win']);
            $this->assertEqualsWithDelta($before - 0.25 + $after / 100, (float) $player->wallet->fresh()->balance, 0.001);
            $this->send($s, 'take', ['line' => 25, 'bet' => 1]);
        }
        $this->assertSame(400, $this->send($s, 'double', [])['code']);                // nothing left to gamble
    }

    public function test_a_bet_off_the_menu_or_over_the_balance_is_refused(): void
    {
        [, $player, $s] = $this->rplsGame();
        $this->round();
        $this->assertSame(400, $this->send($s, 'get', ['line' => 25, 'bet' => 3])['code']);
        $this->assertSame(400, $this->send($s, 'get', ['line' => 20, 'bet' => 1])['code']);
        $player->wallet->update(['balance' => 0.10]);
        $this->assertSame(400, $this->send($s, 'get', ['line' => 25, 'bet' => 1])['code']);
        $this->assertEqualsWithDelta(0.10, (float) $player->wallet->fresh()->balance, 0.001);
    }
}
