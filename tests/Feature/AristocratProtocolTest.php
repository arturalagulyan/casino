<?php

namespace Tests\Feature;

use App\Enums\ClientProtocol;
use App\Models\AristocratRound;
use App\Models\Game;
use App\Models\GameBank;
use App\Models\GameSession;
use App\Models\GameTemplate;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Aristocrat rounds are recorded at bet 1 and served × the bet; the whole win
 * is paid at the spin, each reply's balance showing what Aristocrat's would
 * (its own win in, the free spins still to come not); replies carry the hash
 * and signature the clients check.
 */
class AristocratProtocolTest extends TestCase
{
    use RefreshDatabase;

    private const array INIT = ['cmd' => 'gameInit', 'balance' => 10000, 'betInfo' => ['balanceInCredit' => false, 'denomination' => 0.01, 'bet' => 1, 'lines' => 25],
        'betSettings' => ['balanceInCredit' => false, 'denomination' => [0.01], 'bets' => [1, 2, 5], 'lines' => [25]], 'restore' => false];

    /** @return array{0: Game, 1: User, 2: GameSession} */
    private function aristocratGame(): array
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $shop = Shop::create(['name' => 'A', 'slug' => 'a', 'frontend' => 'default', 'currency' => 'EUR',
            'rtp_percent' => 96, 'max_win_multiplier' => 5000, 'player_limit' => 100000]);
        GameBank::create(['shop_id' => $shop->id, 'currency' => 'EUR', 'slots' => 100000]);
        $tpl = GameTemplate::create([
            'code' => 'TestAristocrat', 'title' => 'Test Aristocrat', 'engine' => 'internal', 'device' => 'both', 'bank_type' => 'slots',
            'client_protocol' => ClientProtocol::Aristocrat, 'default_denomination' => 1,
            'bonus_config' => ['aristocrat' => ['game_key' => 'tg_html', 'name' => 'Test', 'cocos' => false, 'lines' => 25, 'cost' => 25,
                'bets' => [1, 2, 5], 'init' => self::INIT, 'info' => ['name' => 'Test', 'systemName' => 'tg', 'type' => 'aristocrat']]],
        ]);
        $game = Game::create(['shop_id' => $shop->id, 'template_id' => $tpl->id, 'bank_type' => 'slots', 'denomination' => 1,
            'is_visible' => true, 'bet_options' => [0.25, 0.5, 1.25], 'rtp_percent' => 96, 'max_win_multiplier' => 5000]);
        $player = User::factory()->create(['shop_id' => $shop->id, 'currency' => 'EUR']);
        $player->assignRole('user');
        $player->wallet->update(['balance' => 100]);
        $session = GameSession::create(['user_id' => $player->id, 'game_id' => $game->id, 'token' => 'ar'.uniqid(), 'is_active' => true]);

        return [$game, $player, $session];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function send(GameSession $s, string $cmd, array $args = []): array
    {
        $r = $this->post("/aristocrat/{$s->token}/spin", ['cmd' => $cmd, 'session' => $s->token] + $args)->assertOk();

        return (array) json_decode((string) $r->getContent(), true);
    }

    /** A free-spins round at bet 1: trigger 50, then 2 free spins of 0 and 70. */
    private function freeSpins(): AristocratRound
    {
        $spin = fn (int $win, array $fs) => ['cmd' => 'gameSpin', 'req' => '', 'reply' => json_encode(['status' => 'success', 'content' => [
            'cmd' => 'gameSpin', 'session' => 'x', 'balance' => 0, 'win' => $win, 'symbols' => [], 'freeSpin' => $fs,
            'winLines' => $win ? [['line' => 1, 'win' => $win, 'o_win' => $win]] : [], 'hash' => 'h']])];

        return AristocratRound::create(['game_key' => 'tg_html', 'bet' => 25, 'win' => 120, 'feature' => true, 'created_at' => now(), 'steps' => [
            $spin(50, ['current' => 0, 'add' => 2, 'total' => 2, 'totalWin' => 50]),
            $spin(0, ['current' => 1, 'add' => 0, 'total' => 2, 'totalWin' => 50]),
            $spin(70, ['current' => 2, 'add' => 0, 'total' => 2, 'totalWin' => 120]),
        ]]);
    }

    public function test_replies_carry_the_hash_and_the_signature_the_clients_check(): void
    {
        [, , $s] = $this->aristocratGame();
        $r = $this->send($s, 'gameInit');
        $c = $r['content'];
        $this->assertSame(10000, $c['balance']);
        $this->assertSame(md5($c['session'].$r['dateTime'].$c['session'].$c['balance']), $c['hash']);
        // ts = key (N characters: kid's 2nd and 4th digits) + HMAC-SHA256(JSON.stringify(content), key)
        $n = (int) (((string) ((int) $r['kid'] + ((int) $r['kid'] < 100000 ? 100000 : 0)))[1].((string) ((int) $r['kid'] + 100000))[3]);
        $key = substr($r['ts'], 0, $n);
        $this->assertSame(hash_hmac('sha256', (string) json_encode($c, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $key), substr($r['ts'], $n));
        $this->assertStringContainsString($c['hash'], $r['content']['hash']);
        $this->assertStringContainsString($r['kid'][0], $r['microtime']);
    }

    public function test_free_spins_are_paid_at_the_trigger_and_shown_as_they_come(): void
    {
        [, $player, $s] = $this->aristocratGame();
        Cache::put('aristocrat:force:tg_html', $this->freeSpins()->id, 60);
        $this->send($s, 'gameInit');

        // bet 2: stake 0.50, the round's 120 × 2 = 2.40 paid at once
        $a = $this->send($s, 'gameSpin', ['lines' => 25, 'bet' => 2, 'denomination' => 0.01])['content'];
        $this->assertSame(100, $a['win']);
        $this->assertSame(100, $a['winLines'][0]['o_win']);
        $this->assertSame(10000 - 50 + 100, $a['balance']);                        // its own win in, the rest not yet
        $this->assertEqualsWithDelta(100 - 0.50 + 2.40, (float) $player->wallet->fresh()->balance, 0.001);
        $b = $this->send($s, 'gameSpin', ['lines' => 25, 'bet' => 2, 'denomination' => 0.01])['content'];
        $this->assertSame(10000 - 50 + 100, $b['balance']);                        // no stake for a free spin
        $c = $this->send($s, 'gameSpin', ['lines' => 25, 'bet' => 2, 'denomination' => 0.01])['content'];
        $this->assertSame(240, $c['freeSpin']['totalWin']);
        $this->assertSame(10000 - 50 + 240, $c['balance']);
        $this->assertEqualsWithDelta(100 - 0.50 + 2.40, (float) $player->wallet->fresh()->balance, 0.001);
    }

    public function test_gamble_doubles_or_loses_the_last_win_and_a_suit_quadruples(): void
    {
        [$game, $player, $s] = $this->aristocratGame();
        $plain = AristocratRound::create(['game_key' => 'tg_html', 'bet' => 25, 'win' => 50, 'feature' => false, 'created_at' => now(), 'steps' => [
            ['cmd' => 'gameSpin', 'req' => '', 'reply' => json_encode(['status' => 'success', 'content' => ['cmd' => 'gameSpin', 'balance' => 0, 'win' => 50, 'freeSpin' => []]])]]]);
        foreach ([['red', true, 100], ['black', false, 0], ['heart', true, 200]] as [$pick, $wins, $after]) {
            Cache::put('aristocrat:force:tg_html', $plain->id, 60);
            $this->send($s, 'gameInit');
            $before = (float) $player->wallet->fresh()->balance;
            $this->send($s, 'gameSpin', ['lines' => 25, 'bet' => 1, 'denomination' => 0.01]);
            $this->mock(\App\Services\GamePlay\Engine\SlotEngine::class, fn ($m) => $m->shouldReceive('gamble')
                ->andReturn(['won' => $wins]));
            $g = $this->send($s, 'gameGamble', ['color' => $pick])['content'];
            $this->assertSame($after, $g['win']);
            $this->assertSame((int) round(($before - 0.25 + $after / 100) * 100), $g['balance']);
            $this->assertEqualsWithDelta($before - 0.25 + $after / 100, (float) $player->wallet->fresh()->balance, 0.001);
            $wins ? $this->assertContains($g['card'], $pick === 'red' ? ['heart', 'diamond'] : [$pick]) : $this->assertContains($g['card'], ['heart', 'diamond']);
            $this->send($s, 'gameTakeWin');
            $this->assertSame('fail', $this->send($s, 'gameGamble', ['color' => 'red'])['status']);   // nothing left to gamble
        }
    }

    public function test_a_bet_off_the_menu_or_over_the_balance_is_refused(): void
    {
        [, $player, $s] = $this->aristocratGame();
        $this->freeSpins();
        $this->send($s, 'gameInit');
        $this->assertSame('fail', $this->send($s, 'gameSpin', ['lines' => 25, 'bet' => 3])['status']);
        $this->assertSame('fail', $this->send($s, 'gameSpin', ['lines' => 20, 'bet' => 1])['status']);
        $player->wallet->update(['balance' => 0.10]);
        $this->assertSame('fail', $this->send($s, 'gameSpin', ['lines' => 25, 'bet' => 1])['status']);
        $this->assertEqualsWithDelta(0.10, (float) $player->wallet->fresh()->balance, 0.001);
    }
}
