<?php

namespace Tests\Feature;

use App\Enums\ClientProtocol;
use App\Models\Game;
use App\Models\GameBank;
use App\Models\GameSession;
use App\Models\GameTemplate;
use App\Models\PushGamingRound;
use App\Models\Shop;
use App\Models\User;
use App\Services\GamePlay\PushGaming\PushGamingLibrary;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Push Gaming rounds are recorded at the smallest bet and served × the player's
 * (the money fields only); the win is paid at the start and the replies show the
 * balance before it. Picks, gambles and what a player carries are ours.
 */
class PushGamingProtocolTest extends TestCase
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
            'client_protocol' => ClientProtocol::PushGaming, 'default_denomination' => 1, 'bonus_config' => ['pushgaming' => self::CONFIG]]);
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

    private const array CONFIG = ['game_key' => 'test_pg', 'bet' => 10, 'stake' => 10, 'modes' => ['buy' => 100, 'dear' => 2000], 'modes_recorded' => ['buy'],
        'setup' => ['config' => ['a' => 1], 'session' => ['currency' => 'EUR'], 'settings' => ['allowedBets' => [10, 20, 50], 'availableFeatures' => [['featureId' => 'buy'], ['featureId' => 'dear']]],
            'latest' => ['actions' => [['actionId' => 1, 'cumulativeWin' => 0, 'endOfPlay' => true, 'steps' => []]]]]];

    /** @param array<string, mixed> $more @return array<string, mixed> an action's reply */
    private static function reply(int $win, array $step = [], array $more = []): array
    {
        return $more + ['actionId' => 7, 'playId' => 7, 'cumulativeWin' => $win, 'endOfPlay' => true, 'totalBet' => 10, 'state' => ['totalWin' => $win],
            'steps' => [['stepNumber' => 0, 'win' => $win, 'winningLines' => [['lineIndex' => 9, 'matchCount' => 3, 'win' => $win]]] + $step]];
    }

    /** @param list<array{0: string, 1: array<string, mixed>}> $steps */
    private function round(int $win, array $steps, string $mode = '', int $bet = 10): PushGamingRound
    {
        return PushGamingRound::create(['game_key' => 'test_pg', 'mode' => $mode, 'bet' => $bet, 'win' => $win, 'feature' => count($steps) > 1,
            'steps' => array_map(fn (array $s) => ['cmd' => $s[0], 'req' => '{}', 'reply' => (string) json_encode($s[1])], $steps), 'created_at' => now()]);
    }

    /** @return array<string, mixed> */
    private function send(GameSession $s, array $body, int $status = 200, string $path = '/actions-v2'): array
    {
        $r = $this->call('POST', "/pushgaming/{$s->token}/engine?{$path}", [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($body));

        return (array) json_decode((string) $r->assertStatus($status)->getContent(), true);
    }

    public function test_the_session_opens_with_our_balance_and_the_features_there_are_rounds_of(): void
    {
        [, $s] = $this->game();
        $this->assertSame(10000, $this->send($s, [], 200, '/sessions')['wallet']['balance']);
        $settings = json_decode((string) $this->get("/pushgaming/{$s->token}/engine?/settings")->assertOk()->getContent(), true);
        $this->assertSame([['featureId' => 'buy']], $settings['availableFeatures']);
        $this->assertSame(['balance' => 10000, 'funds' => [['type' => 'CASH', 'balance' => 10000]]],
            json_decode((string) $this->get("/pushgaming/{$s->token}/engine?/wallet")->assertOk()->getContent(), true));
    }

    public function test_a_spin_is_served_scaled_and_paid(): void
    {
        [$player, $s] = $this->game();
        Cache::put('pushgaming:force:test_pg', $this->round(30, [['spin', self::reply(30)]])->id, 60);
        $a = $this->send($s, ['action' => 'spin', 'bet' => 50])['actions'][0];
        $this->assertSame([150, 50, 150], [$a['cumulativeWin'], $a['totalBet'], $a['steps'][0]['win']]);
        $this->assertSame([9, 3, 150], array_values($a['steps'][0]['winningLines'][0]));
        $this->assertSame(9950, $a['walletData']['walletBalance']);   // the client adds the win
        $this->assertWallet(101, $player);
        foreach (['/actions/1', '/actions-v2/1', '/plays/1'] as $path) {   // the round acknowledged, as each client puts it
            $r = $this->call('PUT', "/pushgaming/{$s->token}/engine?{$path}", [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertOk();
            $this->assertSame([true, 10100], [$r->json('actions.0.actionComplete'), $r->json('actions.0.walletData.walletBalance')]);
        }
        $this->assertSame('no_player_lb', $this->get("/pushgaming/{$s->token}/engine?/player-leaderboard")->assertOk()->json('details.code.0'));
        $this->assertSame(10100, $this->get("/pushgaming/{$s->token}/engine?/wallet")->assertOk()->json('balance'));
    }

    public function test_a_bought_feature_costs_its_price_and_what_cannot_be_played_is_refused(): void
    {
        [$player, $s] = $this->game();
        Cache::put('pushgaming:force:test_pg', $this->round(500, [['spin', self::reply(500)]], 'buy', 1000)->id, 60);
        $this->assertSame(1000, $this->send($s, ['action' => 'buy-feature', 'featureId' => 'buy', 'bet' => 20])['actions'][0]['cumulativeWin']);
        $this->assertWallet(90, $player);
        $this->send($s, ['action' => 'spin', 'bet' => 30], 400);
        $this->send($s, ['action' => 'choice', 'option' => 1], 400);
        $this->send($s, ['action' => 'none'], 400);
        $this->assertWallet(90, $player);
    }

    public function test_the_card_turned_is_the_recorded_one_wherever_it_lies(): void
    {
        [$player, $s] = $this->game();
        $open = self::reply(0, ['pickIndex' => 0, 'picksRemaining' => 0, 'revealed' => [null, null, null, null], 'canPick' => [true, true, true, true]], ['endOfPlay' => false]);
        $done = self::reply(40, ['pickIndex' => 1, 'picksRemaining' => 0, 'revealed' => ['A', 'B', 'C', 'D'], 'canPick' => [false, false, false, false]]);
        Cache::put('pushgaming:force:test_pg', $this->round(40, [['spin', $open], ['choice:1', $done]])->id, 60);
        $this->send($s, ['action' => 'spin', 'bet' => 10]);
        $a = $this->send($s, ['action' => 'choice', 'option' => 3])['actions'];
        $this->assertCount(2, $a);
        $this->assertSame([3, ['A', 'D', 'C', 'B']], [$a[1]['steps'][0]['pickIndex'], $a[1]['steps'][0]['revealed']]);
        $this->assertWallet(100.3, $player);
    }

    public function test_vinyls_are_the_players_own(): void
    {
        [, $s] = $this->game();
        $jar = fn (int $from, int $to) => ['state' => ['totalWin' => 0, 'gigaJarLevelBeforeAction' => ['level' => 1, 'goldVinylCollected' => $from, 'collectiblesNeededForNextLevel' => 20 - $from],
            'gigaJarLevelAfterAction' => ['level' => 1, 'goldVinylCollected' => $to, 'collectiblesNeededForNextLevel' => 20 - $to]]];
        $id = $this->round(0, [['spin', self::reply(0, [], $jar(7, 9))]])->id;
        foreach ([[0, 2], [2, 4]] as $expected) {
            Cache::put('pushgaming:force:test_pg', $id, 60);
            $st = $this->send($s, ['action' => 'spin', 'bet' => 10])['actions'][0]['state'];
            $this->assertSame($expected, [$st['gigaJarLevelBeforeAction']['goldVinylCollected'], $st['gigaJarLevelAfterAction']['goldVinylCollected']]);
        }
    }

    public function test_the_museums_win_can_be_gambled_or_banked(): void
    {
        [$player, $s] = $this->game();
        $spin = ['action' => 'mm-spin', 'bet' => 10, 'gambleEnabled' => true, 'minimumGambleMultiplier' => 5];
        $id = $this->round(60, [['spin', self::reply(60)]])->id;
        Cache::put('pushgaming:force:test_pg', $id, 60);
        $this->send($s, $spin);
        $this->assertWallet(100.5, $player);
        $a = $this->send($s, ['action' => 'mm-money-gamble-choice', 'option' => 2, 'cardIndex' => 1])['actions'];
        $won = end($a)['cumulativeWin'];
        $this->assertContains($won, [0, 120]);
        $this->assertWallet(99.9 + $won / 100, $player);
    }

    public function test_runs_of_linked_spins_are_steered_by_all_their_stakes(): void
    {
        // 80 lost spins and 20 runs of five spins that paid 70 for their 50
        foreach (array_fill(0, 80, [10, 0]) + array_fill(80, 20, [50, 70]) as [$bet, $win]) {
            PushGamingRound::create(['game_key' => 'madcars_pg', 'mode' => '', 'bet' => $bet, 'win' => $win, 'feature' => false, 'steps' => []]);
        }
        $stats = app(PushGamingLibrary::class)->stats('madcars_pg');
        $this->assertEqualsWithDelta(77.8, $stats['rtp'], 0.1);
        // the share of lost draws a run is swapped in for, as ReturnSteering has it at 90 %
        $p = (90 - $stats['rtp']) * $stats['hit'] / ((1 - $stats['hit']) * $stats['rtp']);
        $won = 20 * 70 + 80 * $p * 70;
        $staked = 20 * 50 + 80 * (1 - $p) * 10 + 80 * $p * 50;
        $this->assertGreaterThan(0, $p);
        $this->assertLessThan(1, $p);
        $this->assertEqualsWithDelta(90, 100 * $won / $staked, 0.5);
    }
}
