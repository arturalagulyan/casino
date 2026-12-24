<?php

namespace Tests\Feature;

use App\Enums\ClientProtocol;
use App\Models\Game;
use App\Models\GameBank;
use App\Models\GameSession;
use App\Models\GameTemplate;
use App\Models\NolimitRound;
use App\Models\Shop;
use App\Models\User;
use App\Services\GamePlay\Nolimit\NolimitLibrary;
use App\Services\GamePlay\Nolimit\NolimitLiveClient;
use App\Services\GamePlay\Nolimit\Rc4;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Nolimit City rounds are recorded at the smallest bet and served × the player's;
 * a round's steps are shown one a zeroBet, the balance with the win only at the
 * end; free spins picked otherwise than recorded go on with some recorded so.
 */
class NolimitProtocolTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: GameSession} */
    private function game(): array
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $shop = Shop::create(['name' => 'A', 'slug' => 'a', 'frontend' => 'default', 'currency' => 'EUR',
            'rtp_percent' => 96, 'max_win_multiplier' => 5000, 'player_limit' => 100000]);
        GameBank::create(['shop_id' => $shop->id, 'currency' => 'EUR', 'slots' => 100000]);
        $tpl = GameTemplate::create(['code' => 'Test', 'title' => 'Test', 'engine' => 'internal', 'device' => 'both', 'bank_type' => 'slots',
            'client_protocol' => ClientProtocol::Nolimit, 'default_denomination' => 1, 'bonus_config' => ['nolimit' => self::CONFIG]]);
        $game = Game::create(['shop_id' => $shop->id, 'template_id' => $tpl->id, 'bank_type' => 'slots', 'denomination' => 1,
            'is_visible' => true, 'bet_options' => [0.1, 0.2, 1], 'rtp_percent' => 96, 'max_win_multiplier' => 5000]);
        $player = User::factory()->create(['shop_id' => $shop->id, 'currency' => 'EUR']);
        $player->assignRole('user');
        $player->wallet->update(['balance' => 100]);

        return [$player, GameSession::create(['user_id' => $player->id, 'game_id' => $game->id, 'token' => 't'.uniqid(), 'is_active' => true])];
    }

    private function assertWallet(float $expected, User $player): void
    {
        $this->assertEqualsWithDelta($expected, (float) $player->wallet->fresh()->balance, 1e-9);
    }

    private const array CONFIG = ['game_key' => 'test_nl', 'bet' => 20, 'stake' => 20, 'modes' => ['FREESPIN' => 71, 'DEAR' => 750], 'modes_recorded' => ['FREESPIN'],
        'setup' => ['betLevels' => ['bet' => '0.20', 'betLevels' => ['0.20', '0.40', '1.00']], 'allowedGameFeatures' => ['REPLAY', 'FREESPIN'],
            'game' => ['nextMode' => 'NORMAL', 'featureBuyTimesBetValue' => [['name' => 'FREESPIN', 'price' => 71], ['name' => 'DEAR', 'price' => 750]]]]];

    /** @param list<array{0: string, 1: string, 2: float}> $steps cmd, the mode it leaves the round in, won so far */
    private function round(array $steps, string $mode = '', int $bet = 20): NolimitRound
    {
        $all = [];
        foreach ($steps as $i => [$cmd, $next, $won]) {
            $all[] = ['cmd' => $cmd, 'req' => '{}', 'reply' => (string) json_encode(['game' => ['nextMode' => $next, 'accumulatedRoundWin' => $won, 'freespinsLeft' => 8, 'multiplier' => 3]]
                + ($next === 'NORMAL' ? ['balance' => 50.0] : []))];
        }

        return NolimitRound::create(['game_key' => 'test_nl', 'mode' => $mode, 'bet' => $bet, 'win' => (int) round(end($steps)[2] * 100), 'feature' => count($steps) > 1,
            'steps' => $all, 'created_at' => now()]);
    }

    /** @return array<string, mixed> */
    private function send(GameSession $s, array $content, string $type = 'normal'): array
    {
        $body = Rc4::encrypt('1', (string) json_encode(['type' => $type, 'content' => $content, 'id' => 'me-7']));
        $reply = (array) json_decode((string) $this->call('POST', "/nolimit/{$s->token}/ws", [], [], [], ['CONTENT_TYPE' => 'text/plain'], $body)->assertOk()->getContent(), true);
        $this->assertSame('me-7', $reply['id']);   // Flight Mode waits for the reply to its own request

        return $reply;
    }

    public function test_init_serves_the_setup_with_our_balance_and_the_features_there_are_rounds_of(): void
    {
        [, $s] = $this->game();
        $this->assertStringContainsString("/nolimit/{$s->token}/ws", (string) $this->post("/nolimit/{$s->token}/socket")->assertOk()->json('url'));
        $r = $this->send($s, ['type' => 'init'], 'init');
        $this->assertEquals(100, $r['balance']);
        $this->assertSame(['FREESPIN'], array_column($r['game']['featureBuyTimesBetValue'], 'name'));
        $this->assertSame(['FREESPIN'], $r['allowedGameFeatures']);
    }

    public function test_a_round_is_served_step_by_step_at_the_players_bet(): void
    {
        [$player, $s] = $this->game();
        Cache::put('nolimit:force:test_nl', $this->round([['spin', 'FREESPIN', 0.4], ['next', 'NORMAL', 3.0]])->id, 60);
        $a = $this->send($s, ['type' => 'normalBet', 'bet' => '1.00']);
        $this->assertEquals(2, $a['game']['accumulatedRoundWin']);
        $this->assertSame(3, $a['game']['multiplier']);
        $this->assertArrayNotHasKey('balance', $a);
        $b = $this->send($s, ['type' => 'zeroBet', 'bet' => 0]);
        $this->assertEquals(15, $b['game']['accumulatedRoundWin']);
        $this->assertEquals(114, $b['balance']);
        $this->assertWallet(114, $player);
        $this->assertArrayHasKey('error', $this->send($s, ['type' => 'zeroBet', 'bet' => 0]));
    }

    public function test_a_bought_feature_costs_its_price(): void
    {
        [$player, $s] = $this->game();
        Cache::put('nolimit:force:test_nl', $this->round([['spin', 'NORMAL', 5.0]], 'FREESPIN', 1420)->id, 60);
        $r = $this->send($s, ['type' => 'featureBet', 'bet' => '0.40', 'featureName' => 'FREESPIN']);
        $this->assertEquals(100 - 28.4 + 10, $r['balance']);
        $this->assertWallet(81.6, $player);
    }

    public function test_buys_that_always_win_return_the_target_all_the_same(): void
    {
        foreach ([[40, 1.0], [10, 9.0]] as [$n, $won]) {   // 50% or 450% of a buy of 2.00: 130% on average
            for ($i = 0; $i < $n; $i++) {
                $this->round([['spin', 'NORMAL', $won]], 'FREESPIN', 200);
            }
        }
        foreach ([90, 200] as $target) {
            mt_srand(7);
            $paid = array_sum(array_map(fn () => app(NolimitLibrary::class)->pick('test_nl', $target, 100000, 'FREESPIN')->win, range(1, 1500))) / 1500 / 2;
            $this->assertEqualsWithDelta($target, $paid, 16);
        }
    }

    public function test_what_cannot_be_played_is_refused(): void
    {
        [$player, $s] = $this->game();
        $this->round([['spin', 'NORMAL', 0.0]]);
        foreach ([['type' => 'normalBet', 'bet' => '0.30'], ['type' => 'featureBet', 'bet' => '0.20', 'featureName' => 'DEAR'],
            ['type' => 'featureBet', 'bet' => '0.20'], ['type' => 'zeroBet', 'bet' => 0]] as $q) {
            $this->assertArrayHasKey('error', $this->send($s, $q));
        }
        $this->assertTooDear($s);
        $this->assertWallet(100, $player);
    }

    private function assertTooDear(GameSession $s): void
    {
        $this->round([['spin', 'NORMAL', 0.0]], 'FREESPIN', 1420);
        $this->send($s, ['type' => 'init'], 'init');
        $s->user->wallet->update(['balance' => 10]);
        $this->assertArrayHasKey('error', $this->send($s, ['type' => 'featureBet', 'bet' => '1.00', 'featureName' => 'FREESPIN']));
        $s->user->wallet->update(['balance' => 100]);
    }

    public function test_free_spins_picked_otherwise_go_on_with_some_recorded_so(): void
    {
        [$player, $s] = $this->game();
        $r = $this->round([['spin', 'FREESPIN_PICK', 0.2], ['pick:1', 'FREESPIN', 0.4], ['next', 'NORMAL', 1.2]]);
        $this->round([['spin', 'FREESPIN_PICK', 0.6], ['pick:2', 'FREESPIN', 0.6], ['next', 'NORMAL', 4.6]]);
        Cache::put('nolimit:force:test_nl', $r->id, 60);
        $this->send($s, ['type' => 'normalBet', 'bet' => '0.20']);
        $this->assertWallet(101, $player);
        $this->assertArrayHasKey('error', $this->send($s, ['type' => 'zeroBet', 'bet' => 0, 'playerInteraction' => ['selectedIndex' => '3']]));
        $a = $this->send($s, ['type' => 'zeroBet', 'bet' => 0, 'playerInteraction' => ['selectedIndex' => '2']]);
        $this->assertEquals(0.2, $a['game']['accumulatedRoundWin']);   // this round's own 0.20 so far
        $b = $this->send($s, ['type' => 'zeroBet', 'bet' => 0]);
        $this->assertEquals(4.2, $b['game']['accumulatedRoundWin']);
        $this->assertEquals(104, $b['balance']);
        $this->assertWallet(104, $player);
    }

    public function test_a_total_that_only_pauses_while_a_bonus_starts_is_not_counted_twice(): void
    {
        $g = fn (float $total, float $spin, string $mode, string $next) => ['accumulatedRoundWin' => $total, 'totalSpinWinnings' => $spin, 'mode' => $mode, 'nextMode' => $next];
        // Fire in the Hole: 31.74, nothing while the bonus runs, 31.74 + 6.80 at its end
        $this->assertSame(3854, NolimitLiveClient::won([$g(31.74, 0, 'NORMAL_AVALANCHE', 'BONUS'), $g(0, 0, 'BONUS', 'BONUS'), $g(38.54, 6.8, 'BONUS', 'NORMAL')]));
        // Serial: 3.90, and the free spins' own 18.72
        $this->assertSame(2262, NolimitLiveClient::won([$g(3.9, 3.9, 'RESPIN', 'FREESPIN'), $g(0, 0, 'FREESPIN', 'FREESPIN'), $g(18.72, 18.72, 'FREESPIN', 'NORMAL')]));
    }

    public function test_what_was_won_before_the_free_spins_counts_where_the_total_starts_again(): void
    {
        $g = fn (string $mode, string $next, float $spin, float $total) => ['mode' => $mode, 'nextMode' => $next, 'totalSpinWinnings' => $spin, 'accumulatedRoundWin' => $total];
        $this->assertSame(586, NolimitLiveClient::won([$g('NORMAL', 'RESPIN', 1.22, 1.22), $g('RESPIN', 'FREESPIN', 3.46, 0), $g('FREESPIN', 'FREESPIN_RESPIN', 0.4, 0), $g('FREESPIN_RESPIN', 'NORMAL', 2.4, 2.4)]));
        $this->assertSame(500, NolimitLiveClient::won([$g('NORMAL', 'FREESPIN', 1, 1), $g('FREESPIN', 'NORMAL', 4, 5)]));
    }
}
