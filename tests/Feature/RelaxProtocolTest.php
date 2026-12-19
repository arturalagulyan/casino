<?php

namespace Tests\Feature;

use App\Enums\ClientProtocol;
use App\Models\Game;
use App\Models\GameBank;
use App\Models\GameSession;
use App\Models\GameTemplate;
use App\Models\RelaxRound;
use App\Models\Shop;
use App\Models\User;
use App\Services\GamePlay\Protocol\RelaxProtocol;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Relax rounds are recorded at the smallest bet (10 cents) and served × the
 * player's bet / 10 (the game's money fields only); a bought feature costs its
 * price in bets; a round waiting for a pick goes on down the player's pick.
 */
class RelaxProtocolTest extends TestCase
{
    use RefreshDatabase;

    private const array LOGIN = ['country' => 'UK', 'savedSettings' => ['lastBet' => 10, 'lastBetLines' => 1],
        'refresh' => ['ended' => true, 'win' => 0, 'ba' => 10, 'symbols' => [['L5']]], 'betMultiplier' => 1,
        'config' => ['betSizeOptions' => [10, 20, 50, 100], 'buyFeatureCost' => 100],
        'limits' => ['defaultBet' => 10, 'legalBets' => [10, 20, 50, 100]]];

    /** @return array{0: Game, 1: User, 2: GameSession} */
    private function rgGame(array $login = self::LOGIN, array $modes = ['buy' => 100]): array
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $shop = Shop::create(['name' => 'A', 'slug' => 'a', 'frontend' => 'default', 'currency' => 'EUR',
            'rtp_percent' => 96, 'max_win_multiplier' => 5000, 'player_limit' => 100000]);
        GameBank::create(['shop_id' => $shop->id, 'currency' => 'EUR', 'slots' => 100000]);
        $tpl = GameTemplate::create([
            'code' => 'TestRelax', 'title' => 'Test Relax', 'engine' => 'internal', 'device' => 'both', 'bank_type' => 'slots',
            'client_protocol' => ClientProtocol::Relax, 'default_denomination' => 1,
            'bonus_config' => ['relax' => ['game_key' => 'test_rg', 'game' => 'test_rg', 'game_id' => 'beastmode', 'bet' => 10, 'stake' => 10,
                'login' => $login, 'mode_field' => 'buyFeatureMode', 'modes' => $modes, 'modes_recorded' => array_map('strval', array_keys($modes)),
                'money' => ['winnings[][2]', 'freespins[].runningTotal', 'scatterValues[][]']]],
        ]);
        $game = Game::create(['shop_id' => $shop->id, 'template_id' => $tpl->id, 'bank_type' => 'slots', 'denomination' => 1,
            'is_visible' => true, 'bet_options' => [0.1, 0.2, 0.5, 1], 'rtp_percent' => 96, 'max_win_multiplier' => 5000]);
        $player = User::factory()->create(['shop_id' => $shop->id, 'currency' => 'EUR']);
        $player->assignRole('user');
        $player->wallet->update(['balance' => 100]);
        $session = GameSession::create(['user_id' => $player->id, 'game_id' => $game->id, 'token' => 'rg'.uniqid(), 'is_active' => true]);

        return [$game, $player, $session];
    }

    /** A recorded one-reply round: cost `$cost` at Betboy balance 10000, `$win` cents. */
    private function round(int $win, string $mode = '', int $cost = 10): RelaxRound
    {
        $reply = ['correspondingBa' => $cost, 'stats' => ['b' => 10000 - $cost + $win, 'fm' => 100000, 'currency' => '', 'tokens' => 0], 'ended' => true,
            'subgameTriggered' => $mode !== '', 'winnings' => [['normal', 3, $win, [['x' => 1, 'y' => 2]], 'L7', 2]], 'win' => $win, 'ba' => $cost,
            'freespins' => [['spinsLeft' => 3, 'freeSpinsCount' => 5, 'runningTotal' => $win]], 'scatterValues' => [[0, 20], [5, 0]]];

        return RelaxRound::create(['game_key' => 'test_rg', 'mode' => $mode, 'bet' => $cost, 'win' => $win, 'feature' => $mode !== '',
            'steps' => [['cmd' => 'spin', 'req' => '{}', 'reply' => json_encode($reply)]], 'created_at' => now()]);
    }

    /** A recorded round waiting for a pick (Beast Mode): base `$base` (symbols `$sym`), `$pick` taken, `$rest` won after. */
    private function pickRound(string $sym, int $base, string $pick, int $rest): RelaxRound
    {
        $gens = [['runningTotal' => $base, 'symbols' => [[$sym]], 'scatterCount' => 3]];
        $before = ['correspondingBa' => 10, 'stats' => ['b' => 9990, 'fm' => 100000, 'currency' => '', 'tokens' => 0], 'generations' => $gens,
            'upgradedFreeSpins' => false, 'ended' => false, 'subgameTriggered' => false, 'buyFeature' => false, 'win' => 0, 'ba' => 10];
        $after = ['correspondingBa' => 10, 'stats' => ['b' => 9990 + $base + $rest, 'fm' => 100000, 'currency' => '', 'tokens' => 0], 'generations' => $gens,
            'upgradedFreeSpins' => false, 'ended' => true, 'subgameTriggered' => true, 'buyFeature' => false, 'win' => $base + $rest, 'ba' => 10,
            'pick' => (int) substr($pick, 5), 'freespins' => [['runningTotal' => $rest, 'mode' => $pick]], 'freeSpinsCount' => 7];

        return RelaxRound::create(['game_key' => 'test_rg', 'mode' => '', 'bet' => 10, 'win' => $base + $rest, 'feature' => true, 'steps' => [
            ['cmd' => 'spin', 'req' => '{}', 'reply' => json_encode($before)],
            ['cmd' => $pick, 'req' => '{}', 'reply' => json_encode($after)],
        ], 'created_at' => now()]);
    }

    /** @return array<string, mixed> */
    private function send(GameSession $s, string $action, array $body = []): array
    {
        $r = $this->call('POST', "/relax/{$s->token}/engine?/{$action}", [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($body))->assertOk();

        return (array) json_decode((string) $r->getContent(), true);
    }

    public function test_login_serves_the_recorded_setup_with_our_balance(): void
    {
        [, , $s] = $this->rgGame();
        $t = $this->send($s, 'gettoken', ['gameref' => 'beastmode']);
        $this->assertSame('ok', $t['status']);
        $l = $this->send($s, 'rmlogin', ['token' => 'token']);
        $this->assertSame([10, 20, 50, 100], $l['limits']['legalBets']);
        $this->assertSame(10000, $l['stats']['b']);
        $this->assertTrue($l['refresh']['ended']);
        $this->assertNotEmpty($l['sid']);
        $this->assertSame(['clientconfigurl' => url("/relax/{$s->token}/clientconfig")], json_decode((string) $this->get("/relax/{$s->token}/cdnconfig")->getContent(), true));
    }

    public function test_a_spin_is_served_scaled_and_paid(): void
    {
        [, $player, $s] = $this->rgGame();
        $r = $this->round(30);
        Cache::put('relax:force:test_rg', $r->id, 60);
        $this->send($s, 'rmlogin');
        $p = $this->send($s, 'play', ['ga' => 'spin', 'ba' => 50]);
        $this->assertTrue($p['ended']);
        $this->assertSame(150, $p['win']);
        $this->assertSame(50, $p['ba']);
        $this->assertSame(150, $p['winnings'][0][2]);
        $this->assertSame(3, $p['winnings'][0][1]);     // the line, not money
        $this->assertSame(2, $p['winnings'][0][5]);     // the multiplier
        $this->assertSame(5, $p['freespins'][0]['freeSpinsCount']);
        $this->assertSame(150, $p['freespins'][0]['runningTotal']);
        $this->assertSame([[0, 100], [25, 0]], $p['scatterValues']);
        $this->assertSame(10100, $p['stats']['b']);
        $this->assertEqualsWithDelta(101.0, (float) $player->wallet->fresh()->balance, 1e-9);
        $this->assertSame(['updated' => 'true'], $this->send($s, 'gamefinished'));
    }

    public function test_a_bought_feature_costs_its_price(): void
    {
        [, $player, $s] = $this->rgGame();
        $r = $this->round(4000, 'buy', 1000);
        Cache::put('relax:force:test_rg', $r->id, 60);
        $p = $this->send($s, 'play', ['ga' => 'spin', 'ba' => 2000, 'buyFeature' => true]);
        $this->assertSame(8000, $p['win']);
        $this->assertSame(10000 - 2000 + 8000, $p['stats']['b']);
        $this->assertEqualsWithDelta(160.0, (float) $player->wallet->fresh()->balance, 1e-9);
    }

    public function test_an_illegal_bet_or_feature_is_refused(): void
    {
        [, $player, $s] = $this->rgGame();
        $this->round(0);
        $this->assertSame('error', $this->send($s, 'play', ['ga' => 'spin', 'ba' => 30])['status']);
        $this->assertSame('error', $this->send($s, 'play', ['ga' => 'spin', 'ba' => 50, 'buyFeature' => true])['status']);
        $this->assertSame('error', $this->send($s, 'play', ['ga' => 'pick', 'pick' => 1])['status']);
        $this->assertEqualsWithDelta(100.0, (float) $player->wallet->fresh()->balance, 1e-9);
    }

    public function test_a_pick_as_recorded_goes_on_with_the_round(): void
    {
        [, $player, $s] = $this->rgGame();
        $r = $this->pickRound('H1', 0, 'pick:5', 200);
        Cache::put('relax:force:test_rg', $r->id, 60);
        $a = $this->send($s, 'play', ['ga' => 'spin', 'ba' => 20]);
        $this->assertFalse($a['ended']);
        $this->assertSame(10000 - 20, $a['stats']['b']);     // the win not shown yet
        $b = $this->send($s, 'play', ['ga' => 'pick', 'pick' => 5]);
        $this->assertTrue($b['ended']);
        $this->assertSame(400, $b['win']);
        $this->assertSame(10000 - 20 + 400, $b['stats']['b']);
        $this->assertEqualsWithDelta(103.8, (float) $player->wallet->fresh()->balance, 1e-9);
    }

    public function test_a_pick_taken_otherwise_goes_on_down_that_branch_on_the_players_base_spin(): void
    {
        [, $player, $s] = $this->rgGame();
        $r = $this->pickRound('H1', 0, 'pick:5', 200);
        $this->pickRound('L9', 0, 'pick:1', 500);      // the branch the player takes
        Cache::put('relax:force:test_rg', $r->id, 60);
        $this->send($s, 'play', ['ga' => 'spin', 'ba' => 10]);
        $b = $this->send($s, 'play', ['ga' => 'pick', 'pick' => 1]);
        $this->assertTrue($b['ended']);
        $this->assertSame(1, $b['pick']);
        $this->assertSame('pick:1', $b['freespins'][0]['mode']);
        $this->assertSame('H1', $b['generations'][0]['symbols'][0][0]);    // the player's base spin
        $this->assertSame(500, $b['win']);
        $this->assertSame(10000 - 10 + 500, $b['stats']['b']);
        $this->assertEqualsWithDelta(104.9, (float) $player->wallet->fresh()->balance, 1e-9);
    }

    public function test_classify_tells_money_from_counts(): void
    {
        $mk = fn (array $replies) => array_map(fn ($rep) => new RelaxRound(['steps' => [['cmd' => 'spin', 'req' => '{}', 'reply' => json_encode($rep)]]]), $replies);
        $low = $mk(array_map(fn ($i) => ['win' => $i * 3, 'winnings' => [['normal', $i % 7, $i * 3 + 1, [], 'L5', 1]], 'freespins' => [['runningTotal' => $i * 2 + 1, 'freeSpinsCount' => 1 + $i % 9]]], range(1, 30)));
        $high = $mk(array_map(fn ($i) => ['win' => $i * 15, 'winnings' => [['normal', $i % 7, ($i * 3 + 1) * 5, [], 'L5', 1]], 'freespins' => [['runningTotal' => ($i * 2 + 1) * 5, 'freeSpinsCount' => 1 + $i % 9]]], range(1, 30)));
        $c = RelaxProtocol::classify($low, $high, 5);
        $this->assertSame(['freespins[].runningTotal', 'winnings[][2]'], $c['money']);
    }

    public function test_scale_leaves_the_counts_of_count_kind_tuples(): void
    {
        $reply = ['win' => 20, 'winnings' => [['normal', 13, 20, [], 'L5', 1], ['freespins', 0, 7, [], 'SC', 1], ['symbol', 0, 1, [], 'SC', 1]]];
        $scaled = RelaxProtocol::scale($reply, 5.0, ['win', 'winnings[][2]']);

        $this->assertSame(100, $scaled['win']);
        $this->assertSame(100, $scaled['winnings'][0][2]);
        $this->assertSame(7, $scaled['winnings'][1][2]);
        $this->assertSame(1, $scaled['winnings'][2][2]);
    }
}
