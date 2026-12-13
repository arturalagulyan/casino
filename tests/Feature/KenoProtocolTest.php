<?php

namespace Tests\Feature;

use App\Enums\ClientProtocol;
use App\Models\Game;
use App\Models\GameBank;
use App\Models\GameRound;
use App\Models\GameSession;
use App\Models\GameTemplate;
use App\Models\KenoDraw;
use App\Models\KenoTicket;
use App\Models\Shop;
use App\Models\User;
use App\Services\GamePlay\Keno\KenoMath;
use App\Services\GamePlay\Keno\KenoServer;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Keno Austria: one shared draw every 180 s; a ticket placed before a draw (up
 * to 5 s before) plays on it, its stake taken at once, its payout (stake × the
 * client's paytable) credited 58 s after the draw.
 */
class KenoProtocolTest extends TestCase
{
    use RefreshDatabase;

    /** A draw time (round R is drawn at R × 180) */
    private const int ROUND = 9_844_000;

    /** @return array{0: Game, 1: User, 2: GameSession, 3: Shop} */
    private function kenoGame(float $bank = 100000): array
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $shop = Shop::create(['name' => 'A', 'slug' => 'a', 'frontend' => 'default', 'currency' => 'EUR',
            'rtp_percent' => 96, 'max_win_multiplier' => 5000, 'player_limit' => 100000]);
        GameBank::create(['shop_id' => $shop->id, 'currency' => 'EUR', 'slots' => $bank]);
        $tpl = GameTemplate::create([
            'code' => 'TestKeno', 'title' => 'Test Keno', 'engine' => 'internal', 'device' => 'both', 'bank_type' => 'slots',
            'client_protocol' => ClientProtocol::Keno, 'default_denomination' => 1, 'bonus_config' => ['keno' => ['game_key' => 'keno_austria']],
        ]);
        $game = Game::create(['shop_id' => $shop->id, 'template_id' => $tpl->id, 'bank_type' => 'slots', 'denomination' => 1,
            'is_visible' => true, 'bet_options' => [0.5, 1, 2, 5, 10, 20, 50], 'rtp_percent' => 76, 'max_win_multiplier' => 5000]);
        $player = User::factory()->create(['shop_id' => $shop->id, 'currency' => 'EUR']);
        $player->assignRole('user');
        $player->wallet->update(['balance' => 100]);
        $session = GameSession::create(['user_id' => $player->id, 'game_id' => $game->id, 'token' => 'kn'.uniqid(), 'is_active' => true]);

        return [$game, $player, $session, $shop];
    }

    private function at(int $round, int $second): void
    {
        $this->travelTo(Carbon::createFromTimestamp($round * KenoServer::CYCLE + $second));
    }

    private function send(GameSession $s, string $c, string $p = '0'): string
    {
        return (string) $this->post("/keno/{$s->token}/engine?", ['c' => $c, 'p' => $p, 'x' => '1'])->assertOk()->getContent();
    }

    /** @return array<int|string, mixed> */
    private function reply(GameSession $s, string $c, string $p = '0'): array
    {
        return (array) json_decode($this->send($s, $c, $p), true);
    }

    /** The draw of `$round`, made ahead with these numbers first (then the rest of 1–80 up to 20) */
    private function fixDraw(int $round, array $first): void
    {
        $numbers = array_values(array_unique(array_merge($first, range(80, 1, -1))));
        KenoDraw::query()->insert(['round' => $round, 'numbers' => json_encode(array_slice($numbers, 0, 20)), 'drawn_at' => now()]);
    }

    public function test_the_paytable_returns_what_the_client_says(): void
    {
        $this->assertEqualsWithDelta(0.75, KenoMath::rtp(1), 1e-9);
        $this->assertEqualsWithDelta(0.7622, KenoMath::rtp(10), 1e-4);
        $draw = KenoMath::draw();
        $this->assertCount(20, array_unique($draw));
        $this->assertSame([], array_filter($draw, fn (int $n) => $n < 1 || $n > 80));
    }

    public function test_login_and_credit_carry_our_balance_and_stake_limits(): void
    {
        [, , $s] = $this->kenoGame();
        $login = $this->reply($s, '100');
        $this->assertSame('0', $login[0]);
        $this->assertSame('1', $login[10]);                 // Keno on
        $this->assertSame([100, 0.5, 1, 2, 0.5, 50], [$login[15], $login[18], $login[19], $login[20], $login[21], $login[22]]);
        $this->assertSame([['c' => 100, 'remote' => '1']], $this->reply($s, '103'));
    }

    public function test_a_ticket_takes_its_stake_and_wins_by_the_paytable_once_settled(): void
    {
        [, $player, $s] = $this->kenoGame();
        $this->at(self::ROUND - 1, 30);                    // 150 s before the draw of ROUND
        $r = $this->reply($s, '905', '{"stk":"2","nms":"7,3,12,40,55"}');
        $this->assertSame(0, $r[0]['msg']);
        $this->assertStringContainsString('3&nbsp;7&nbsp;12&nbsp;40&nbsp;55', $r[0]['rzlt']);
        $this->assertEqualsWithDelta(98.0, (float) $player->wallet->fresh()->balance, 1e-9);
        $ticket = KenoTicket::sole();
        $this->assertSame([self::ROUND, [3, 7, 12, 40, 55], 'OPEN'], [$ticket->round, $ticket->numbers, $ticket->status]);

        $this->fixDraw(self::ROUND, [3, 7, 12, 40]);         // 4 of 5: × 20
        $this->at(self::ROUND, 30);                         // drawn, balls still showing: not paid yet
        $this->send($s, '903');
        $this->assertSame('OPEN', $ticket->fresh()->status);
        $this->assertEqualsWithDelta(98.0, (float) $player->wallet->fresh()->balance, 1e-9);

        $this->at(self::ROUND, KenoServer::SETTLE_AFTER);
        $this->assertSame([['c' => 138, 'remote' => '1']], $this->reply($s, '103'));
        $ticket->refresh();
        $this->assertSame(['WON', 4, '40.00'], [$ticket->status, $ticket->hits, $ticket->payout]);
        $this->assertSame([2.0, 40.0], [(float) GameRound::query()->sum('bet'), (float) GameRound::query()->sum('win')]);

        $this->at(self::ROUND, 120);                        // paid once
        $this->send($s, '903');
        $this->assertEqualsWithDelta(138.0, (float) $player->wallet->fresh()->balance, 1e-9);
    }

    public function test_tickets_settle_without_their_player_on_the_schedule(): void
    {
        [, $player] = $this->kenoGame();
        $this->at(self::ROUND - 1, 100);
        $ticket = KenoTicket::create(['user_id' => $player->id, 'game_id' => Game::sole()->id, 'shop_id' => $player->shop_id,
            'round' => self::ROUND, 'numbers' => [9], 'stake' => 1, 'status' => 'OPEN']);
        $this->fixDraw(self::ROUND, [1, 2, 3]);              // 9 not among the first 20 (80…)
        $this->at(self::ROUND, 70);
        $this->artisan('keno:settle')->assertSuccessful();
        $this->assertSame(['LOST', 0], [$ticket->fresh()->status, $ticket->fresh()->hits]);
        $this->assertEqualsWithDelta(100.0, (float) $player->wallet->fresh()->balance, 1e-9);
    }

    public function test_bets_close_before_the_draw_and_stakes_keep_to_the_limits(): void
    {
        [, $player, $s] = $this->kenoGame();
        $this->at(self::ROUND - 1, 176);                    // 4 s to go
        $this->assertSame('-3', $this->reply($s, '905', '{"stk":"1","nms":"1"}')[0]['msg']);
        $this->at(self::ROUND - 1, 10);
        $this->assertSame('-1', $this->reply($s, '905', '{"stk":"0.1","nms":"1"}')[0]['msg']);       // under 0.5
        $this->assertSame('-1', $this->reply($s, '905', '{"stk":"51","nms":"1"}')[0]['msg']);        // over 50
        $this->assertSame('-1', $this->reply($s, '905', '{"stk":"1","nms":"1,2,3,4,5,6,7,8,9,10,11"}')[0]['msg']);
        $this->assertSame('-1', $this->reply($s, '905', '{"stk":"1","nms":"0,81"}')[0]['msg']);
        $this->assertSame('-1', $this->reply($s, '905', '{"stk":"1","nms":"4,4"}')[0]['msg']);
        $player->wallet->update(['balance' => 3]);
        $this->assertSame('-2', $this->reply($s, '905', '{"stk":"5","nms":"1"}')[0]['msg']);
        $this->assertSame(0, KenoTicket::count());
        $this->assertEqualsWithDelta(3.0, (float) $player->wallet->fresh()->balance, 1e-9);
    }

    public function test_the_draw_shows_its_balls_countdown_and_wintable(): void
    {
        [, , $s] = $this->kenoGame();
        $this->at(self::ROUND - 1, 10);
        $this->send($s, '905', '{"stk":"1","nms":"5,6"}');
        $this->send($s, '905', '{"stk":"1","nms":"5"}');
        $this->fixDraw(self::ROUND, [5, 40, 6]);
        $this->at(self::ROUND, 3);
        $d = $this->reply($s, '903')[0];
        $this->assertSame([177, (string) self::ROUND, '5', '40', '6', '0'], [$d['sec'], $d['round'], $d['i1'], $d['i2'], $d['i3'], $d['i21']]);
        $w = json_decode($d['pogodjeni'], true);
        $this->assertCount(20, $w);
        $this->assertSame(2, $w[0]['p1']);                  // after ball 1 (5): both tickets 1 hit
        $this->assertSame([1, 1], [$w[2]['p1'], $w[2]['p2']]);   // after ball 3 (6): 5,6 has 2
        $this->assertSame('177', $this->send($s, '901'));
        $winners = $this->reply($s, '903b', '{"sid":""}');
        $this->assertEquals([6, 3], array_column($winners, 'win'));   // 2 of 2: × 6; 1 of 1: × 3
    }

    public function test_tickets_and_results_lists_keep_betboys_shapes(): void
    {
        [, , $s] = $this->kenoGame();
        $this->at(self::ROUND - 1, 10);
        $this->send($s, '905', '{"stk":"0.5","nms":"11,22,33"}');
        $day = '{"from":"'.now()->format('Y-n-j').'","to":"'.now()->format('Y-n-j').'"}';
        $t = $this->reply($s, '904', $day)[0];
        $this->assertSame(['11', '22', '33', 0, '0.5', 'OPEN', '0.00', null],
            [$t['b0'], $t['b1'], $t['b2'], $t['b3'], $t['stk'], $t['status'], $t['payout'], $t['i1']]);

        $this->fixDraw(self::ROUND, [22, 1]);
        $this->at(self::ROUND, 60);
        $t = $this->reply($s, '904', $day)[0];
        $this->assertSame(['LOST', '0.00', '22', '1'], [$t['status'], $t['payout'], $t['i1'], $t['i2']]);   // 1 of 3 pays nothing
        $r = $this->reply($s, '904a', $day);
        $this->assertSame([(string) self::ROUND, '22', ''], [$r[0]['roundid'], $r[0]['i1'], $r[0]['i21']]);
    }

    public function test_a_draw_the_bank_cannot_pay_is_drawn_again(): void
    {
        [, $player, $s] = $this->kenoGame(bank: 0);
        for ($k = 0; $k < 15; $k++) {
            $round = self::ROUND + $k;
            $this->at($round - 1, 10);
            $this->assertSame(0, $this->reply($s, '905', '{"stk":"1","nms":"5"}')[0]['msg']);
            GameBank::query()->update(['slots' => 0]);      // the stake fed it: empty again
            $this->at($round, 1);
            $this->send($s, '903');
            $this->assertNotContains(5, KenoDraw::findOrFail($round)->numbers);   // 5 drawn would owe 3 to an empty bank
        }
    }

    public function test_an_unknown_session_is_sent_back_to_login(): void
    {
        $this->assertSame('-101', (string) $this->post('/keno/nope/engine?', ['c' => '100', 'p' => '0'])->assertOk()->getContent());
    }
}
