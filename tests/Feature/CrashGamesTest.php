<?php

namespace Tests\Feature;

use App\Enums\ClientProtocol;
use App\Models\Game;
use App\Models\GameBank;
use App\Models\GameSession;
use App\Models\GameTemplate;
use App\Models\Shop;
use App\Models\User;
use App\Services\GamePlay\Crash\CrashBet;
use App\Services\GamePlay\Crash\CrashMath;
use App\Services\GamePlay\Crash\CrashTable;
use App\Services\GamePlay\Crash\CrashWallet;
use App\Services\GamePlay\Crash\PlinkoServer;
use App\Services\GamePlay\Crash\RocketmanWire;
use App\Services\GamePlay\Crash\Scheduler;
use App\Services\GamePlay\Crash\Sfs2x;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Betboy's crash games on our side: rounds drawn from the shop's RTP and run
 * by a {@see CrashTable} (stakes taken at take-off, cash-outs valued by the
 * server clock), Aviator's SmartFox codec, Plinko's GraphQL drop.
 */
class CrashGamesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: Game, 1: User, 2: GameSession} */
    private function crashGame(string $kind, array $extra = []): array
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $shop = Shop::create(['name' => 'A', 'slug' => 'a', 'frontend' => 'default', 'currency' => 'EUR',
            'rtp_percent' => 96, 'max_win_multiplier' => 5000, 'player_limit' => 100000]);
        GameBank::create(['shop_id' => $shop->id, 'currency' => 'EUR', 'slots' => 100000]);
        $tpl = GameTemplate::create([
            'code' => 'Test'.ucfirst($kind), 'title' => 'Test '.$kind, 'engine' => 'internal', 'device' => 'both', 'bank_type' => 'slots',
            'client_protocol' => ClientProtocol::Crash, 'default_denomination' => 1,
            'bonus_config' => ['crash' => ['kind' => $kind, 'game_key' => $kind.'_test'] + $extra],
        ]);
        $game = Game::create(['shop_id' => $shop->id, 'template_id' => $tpl->id, 'bank_type' => 'slots', 'denomination' => 1,
            'is_visible' => true, 'bet_options' => [0.1, 0.5, 1, 5, 10], 'rtp_percent' => 96, 'max_win_multiplier' => 5000]);
        $player = User::factory()->create(['shop_id' => $shop->id, 'currency' => 'EUR']);
        $player->assignRole('user');
        $player->wallet->update(['balance' => 100]);
        $session = GameSession::create(['user_id' => $player->id, 'game_id' => $game->id, 'token' => str_repeat('c', 20).uniqid(), 'is_active' => true]);

        return [$game, $player, $session];
    }

    /** A table on a hand-cranked clock; frames sent land in $sent. */
    private function table(GameSession $session, array &$sent, ManualClock $clock): CrashTable
    {
        return new CrashTable(new CrashWallet($session->token), new RocketmanWire, $clock,
            function (string $f) use (&$sent) {
                $sent[] = $f;
            }, 'rocketman');
    }

    public function test_crash_points_follow_the_rtp_and_respect_the_cap(): void
    {
        $this->assertSame(1.0, CrashMath::draw(96, 10000, 0.0));        // 0.96 → an instant crash
        $this->assertSame(1.92, CrashMath::draw(96, 10000, 0.5));
        $this->assertSame(9.6, CrashMath::draw(96, 10000, 0.9));
        $this->assertSame(3.0, CrashMath::draw(96, 3, 0.999));          // capped
        // P(X ≥ 2) = r / 2: a player always cashing out at 2× gets r back
        mt_srand(7);
        $hits = 0;
        for ($i = 0; $i < 20000; $i++) {
            $hits += CrashMath::draw(90) >= 2.0 ? 1 : 0;
        }
        $this->assertEqualsWithDelta(0.45, $hits / 20000, 0.015);
        $this->assertEqualsWithDelta(2.0, CrashMath::at(CrashMath::msFor(2.0) + 1), 0.01);
    }

    public function test_sfs2x_packets_round_trip(): void
    {
        $packet = Sfs2x::extension('x', ['code' => 200, 'x' => 1.5, 'list' => [1, 'a', true], 'o' => Sfs2x::obj(['n' => null])]);
        $this->assertSame(0x80, ord($packet[0]));
        $this->assertSame(['c' => 1, 'a' => 13, 'p' => ['c' => 'x', 'r' => -1,
            'p' => ['code' => 200, 'x' => 1.5, 'list' => [1, 'a', true], 'o' => ['n' => null]]]], Sfs2x::decode($packet));
        // the client's handshake as captured on Betboy
        $hello = hex2bin('80003212000300016302000001610300000001701200020003617069080005312e382e340002636c08000a4a617661536372697074');
        $this->assertSame(['c' => 0, 'a' => 0, 'p' => ['api' => '1.8.4', 'cl' => 'JavaScript']], Sfs2x::decode($hello));
    }

    public function test_a_round_takes_the_stake_at_takeoff_and_pays_a_cash_out(): void
    {
        [, $player, $session] = $this->crashGame('rocketman');
        $sent = [];
        $clock = new ManualClock;
        $table = $this->table($session, $sent, $clock);
        $table->start();
        $table->message('42["login",{}]');
        $this->assertSame(CrashTable::BETTING, $table->phase);

        $bet = $table->placeBet(1, 5.0);
        $this->assertInstanceOf(CrashBet::class, $bet);
        $this->assertSame(95.0, $table->balance());                     // shown less the stake…
        $this->assertSame(100.0, (float) $player->wallet->fresh()->balance);   // …taken only at take-off

        mt_srand(3);
        $clock->advance(5000);                                           // take-off
        $this->assertSame(CrashBet::ACTIVE, $bet->status);
        $this->assertSame(95.0, (float) $player->wallet->fresh()->balance);

        $clock->advance(CrashMath::msFor(1.5) + 5);
        if ($table->phase === CrashTable::FLYING) {
            $table->message('42["cashout",{"ticket_id":'.$bet->id.',"mp":1.5,"is_autocashout":false}]');
            $done = $bet;
            $this->assertSame(CrashBet::CASHED, $done->status);
            $this->assertSame(1.5, $done->x);
            $this->assertSame(7.5, $done->win);
            $this->assertSame(102.5, (float) $player->wallet->fresh()->balance);
            $this->assertStringContainsString('cashout_ack', implode("\n", $sent));
        } else {
            $this->assertSame(CrashBet::LOST, $bet->status);   // crashed below 1.5: the stake is gone
        }
    }

    public function test_a_cash_out_after_the_crash_is_refused(): void
    {
        [, $player, $session] = $this->crashGame('rocketman');
        $sent = [];
        $clock = new ManualClock;
        $table = $this->table($session, $sent, $clock);
        $table->start();
        $bet = $table->placeBet(1, 1.0);
        $clock->advance(5000);
        $clock->advance(CrashMath::msFor(CrashMath::CEILING) + 1000);   // past any crash point
        $this->assertSame('state', $table->cashOut($bet));
        $this->assertSame(CrashBet::LOST, $bet->status);
        $this->assertSame(99.0, (float) $player->wallet->fresh()->balance);
    }

    public function test_cancelled_and_unaffordable_bets_cost_nothing(): void
    {
        [, $player, $session] = $this->crashGame('rocketman');
        $sent = [];
        $clock = new ManualClock;
        $table = $this->table($session, $sent, $clock);
        $table->start();
        $this->assertSame('limits', $table->placeBet(1, 500.0));
        $bet = $table->placeBet(1, 10.0);
        $this->assertTrue($table->cancelBet($bet));
        $this->assertSame(100.0, $table->balance());
        $player->wallet->update(['balance' => 3]);
        $this->assertSame('funds', $table->placeBet(2, 5.0));
        $clock->advance(5000);
        $this->assertSame(3.0, (float) $player->wallet->fresh()->balance);
    }

    public function test_leaving_mid_flight_pays_an_auto_cash_out_below_the_crash(): void
    {
        [, $player, $session] = $this->crashGame('rocketman');
        $sent = [];
        $clock = new ManualClock;
        mt_srand(11);
        for ($try = 0; $try < 50; $try++) {
            $table = $this->table($session, $sent, $clock);
            $table->start();
            $bet = $table->placeBet(1, 1.0, 1.01);
            $clock->advance(5000);
            $table->close();
            if ($bet->status === CrashBet::CASHED) {
                $this->assertSame(1.01, $bet->x);

                return;
            }
            $this->assertSame(CrashBet::LOST, $bet->status);   // an instant crash at 1.00
        }
        $this->fail('no round flew past 1.01 in 50 tries');
    }

    public function test_plinko_drops_pay_the_board_and_land_where_they_pay(): void
    {
        $payouts = [];
        foreach (range(8, 16) as $rows) {
            foreach (['low', 'medium', 'high'] as $risk) {
                $half = array_map(fn ($k) => $k === 0 ? 0.5 : (float) ($k + 1), range(0, intdiv($rows, 2)));
                $payouts[] = ['rows' => $rows, 'risk' => $risk, 'payouts' => array_merge(array_reverse(array_slice($half, $rows % 2 ? 0 : 1)), $half)];
            }
        }
        [, $player, $session] = $this->crashGame('plinko', ['payouts' => $payouts, 'graphql' => ['PlinkoPayouts' => '{"data":{"info":{"plinkoPayouts":[]}}}']]);
        $points = json_decode((string) file_get_contents(resource_path('crash/plinko-points.json')), true);

        $r = $this->postJson("/crash/{$session->token}/st/ws", ['query' => 'mutation PlinkoBet($amount: Float!) { plinkoBet(amount: $amount) { id } }',
            'variables' => ['amount' => 1, 'rows' => 12, 'risk' => 'medium', 'currency' => 'btc', 'identifier' => 'x']])->assertOk();
        $bet = $r->json('data.plinkoBet');
        $slot = count(array_filter($bet['state']['path'], fn ($s) => $s === 'R'));
        $this->assertCount(12, $bet['state']['path']);
        $this->assertSame($payouts[array_search(true, array_map(fn ($p) => $p['rows'] === 12 && $p['risk'] === 'medium', $payouts))]['payouts'][$slot], (float) $bet['payoutMultiplier']);
        $this->assertContains((float) $bet['state']['point'], array_map('floatval', $points['12'][(string) $slot]));
        $this->assertEqualsWithDelta(99 + (float) $bet['payout'], (float) $player->wallet->fresh()->balance, 0.001);
        $this->assertSame((float) $bet['balance'], (float) $player->wallet->fresh()->balance);

        $this->postJson("/crash/{$session->token}/st/ws", ['query' => "query PlinkoPayouts {\n info { plinkoPayouts { rows } } }"])
            ->assertOk()->assertExactJson(['data' => ['info' => ['plinkoPayouts' => []]]]);
        $this->postJson("/crash/{$session->token}/st/ws", ['query' => "query UserBalances {\n user { id } }"])
            ->assertOk()->assertJsonPath('data.user.balances.0.available.currency', 'btc');
        $this->postJson("/crash/{$session->token}/st/ws", ['query' => 'mutation PlinkoBet($amount: Float!) { plinkoBet(amount: $amount) { id } }', 'variables' => ['amount' => 1000, 'rows' => 12, 'risk' => 'low']])
            ->assertOk()->assertJsonPath('errors.0.message', 'Invalid bet');
    }

    public function test_plinko_slots_are_steered_to_the_rtp(): void
    {
        // Stake's 16-row medium board: 99.3 % as drawn
        $payouts = [110, 41, 10, 5, 3, 1.5, 1, 0.5, 0.3, 0.5, 1, 1.5, 3, 5, 10, 41, 110];
        $server = new PlinkoServer;
        mt_srand(5);
        foreach ([90.0, 97.0] as $rtp) {
            $paid = 0.0;
            for ($i = 0; $i < 40000; $i++) {
                $paid += $payouts[$server->slot($payouts, 16, $rtp, 5000)];
            }
            $this->assertEqualsWithDelta($rtp, 100 * $paid / 40000, 2.5, "steered to {$rtp}");
        }
        // a slot the budget can't pay is swapped for one it can
        for ($i = 0; $i < 2000; $i++) {
            $this->assertLessThanOrEqual(5, $payouts[$server->slot($payouts, 16, 99, 5)]);
        }
    }

    public function test_the_http_handshakes_answer(): void
    {
        [, , $session] = $this->crashGame('jetx');
        $this->getJson("/crash/{$session->token}/sg/negotiate.php?clientProtocol=1.5")->assertOk()
            ->assertJsonPath('Url', "/crash/{$session->token}/sg/jetx_ssg/ws")->assertJsonPath('TryWebSockets', true);
        $this->getJson('/crash/sg/start.php?transport=webSockets')->assertOk()->assertExactJson(['Response' => 'started']);
        $this->getJson('/crash/'.str_repeat('z', 40).'/sg/negotiate.php')->assertNotFound();
    }
}

/** A {@see Scheduler} driven by hand: advance() fires what falls due, in order. */
class ManualClock implements Scheduler
{
    private float $now = 1_000_000.0;

    private int $next = 1;

    /** @var array<int, array{at: float, every: ?float, fn: callable}> */
    private array $timers = [];

    public function now(): float
    {
        return $this->now;
    }

    public function after(float $ms, callable $fn): int
    {
        $this->timers[$this->next] = ['at' => $this->now + $ms, 'every' => null, 'fn' => $fn];

        return $this->next++;
    }

    public function every(float $ms, callable $fn): int
    {
        $this->timers[$this->next] = ['at' => $this->now + $ms, 'every' => $ms, 'fn' => $fn];

        return $this->next++;
    }

    public function cancel(int $id): void
    {
        unset($this->timers[$id]);
    }

    public function advance(float $ms): void
    {
        $until = $this->now + $ms;
        while (true) {
            $due = null;
            foreach ($this->timers as $id => $t) {
                if ($t['at'] <= $until && ($due === null || $t['at'] < $this->timers[$due]['at'])) {
                    $due = $id;
                }
            }
            if ($due === null) {
                break;
            }
            $t = $this->timers[$due];
            $this->now = $t['at'];
            if ($t['every'] !== null) {
                $this->timers[$due]['at'] += $t['every'];
            } else {
                unset($this->timers[$due]);
            }
            ($t['fn'])();
        }
        $this->now = $until;
    }
}
