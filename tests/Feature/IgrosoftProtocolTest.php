<?php

namespace Tests\Feature;

use App\Enums\ClientProtocol;
use App\Models\Game;
use App\Models\GameBank;
use App\Models\GameSession;
use App\Models\GameTemplate;
use App\Models\IgrosoftRound;
use App\Models\Shop;
use App\Models\User;
use App\Services\GamePlay\Protocol\IgrosoftProtocol;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Igrosoft rounds are recorded at 1 credit a line on all 9 lines and served
 * at the player's denomination, bet a line and line count: line wins on the
 * lines played, bonus wins Coef × the total bet, the whole win paid at the
 * spin but shown only once collected (finish); risk doubles or loses it.
 */
class IgrosoftProtocolTest extends TestCase
{
    use RefreshDatabase;

    private const array INIT = ['args' => [], 'cmd' => 'init', 'Amount' => '100.00', 'BetArray' => [1, 2, 3, 4, 5], 'Credit' => 100,
        'Currency' => ' ', 'Denomination' => '1.00', 'Denominations' => ['100' => '1.00'], 'GameCode' => 'tg', 'HelpCoef' => [[0, 0, 0]],
        'LastBet' => 1, 'LastLines' => 9, 'MaxWin' => 37500, 'NetPosition' => '0.00', 'RTP' => ['94.00'], 'RawCredit' => 100,
        'Reels' => [[1, 2, 3, 4, 5], [6, 7, 8, 1, 2], [3, 4, 5, 6, 7]], 'Win' => 0];

    /** @return array{0: Game, 1: User, 2: GameSession} */
    private function igrosoftGame(): array
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $shop = Shop::create(['name' => 'A', 'slug' => 'a', 'frontend' => 'default', 'currency' => 'EUR',
            'rtp_percent' => 96, 'max_win_multiplier' => 5000, 'player_limit' => 100000]);
        GameBank::create(['shop_id' => $shop->id, 'currency' => 'EUR', 'slots' => 100000]);
        $tpl = GameTemplate::create([
            'code' => 'TestIgrosoft', 'title' => 'Test Igrosoft', 'engine' => 'internal', 'device' => 'both', 'bank_type' => 'slots',
            'client_protocol' => ClientProtocol::Igrosoft, 'default_denomination' => 1,
            'bonus_config' => ['igrosoft' => ['game_key' => 'tg_original_html', 'game' => 'tg', 'lines' => 9, 'denoms' => [1, 10, 100], 'init' => self::INIT]],
        ]);
        $game = Game::create(['shop_id' => $shop->id, 'template_id' => $tpl->id, 'bank_type' => 'slots', 'denomination' => 1,
            'is_visible' => true, 'bet_options' => [0.09, 0.9, 9], 'rtp_percent' => 96, 'max_win_multiplier' => 5000]);
        $player = User::factory()->create(['shop_id' => $shop->id, 'currency' => 'EUR']);
        $player->assignRole('user');
        $player->wallet->update(['balance' => 100]);
        $session = GameSession::create(['user_id' => $player->id, 'game_id' => $game->id, 'token' => 'ig'.uniqid(), 'is_active' => true]);

        return [$game, $player, $session];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function send(GameSession $s, string $cmd, array $args = []): array
    {
        $r = $this->call('POST', "/igrosoft/{$s->token}/spin?tg//{$cmd}", [], [], [], ['CONTENT_TYPE' => 'text/plain'],
            (string) json_encode(['req-id' => 1, 'tid' => 0] + $args))->assertOk();

        return (array) json_decode((string) $r->getContent(), true);
    }

    /** A round recorded on 9 lines: a line-2 win of 5, a line-8 win of 10, a bonus of Coef 4 (36) and a lost box. */
    private function round(): IgrosoftRound
    {
        $start = ['args' => ['Denom' => 100, 'Bet' => 1, 'Lines' => 9], 'cmd' => 'start', 'TotalBet' => 9, 'LastBet' => 1, 'LastLines' => 9,
            'Reels' => [[0, 2, 3, 4, 0], [6, 7, 8, 1, 2], [3, 4, 0, 6, 7]], 'Win' => 51,
            'LineWins' => [['Pos' => ['0', '0', '0', '-1', '-1'], 'Element' => 3, 'Count' => 3, 'Line' => 2, 'Coef' => 5, 'Win' => 5],
                ['Pos' => ['1', '1', '1', '-1', '-1'], 'Element' => 4, 'Count' => 3, 'Line' => 8, 'Coef' => 10, 'Win' => 10]],
            'BonusWins' => [['Coef' => 4, 'Win' => 36], ['Coef' => 55, 'Win' => 0]], 'RiskCard' => 25,
            'Amount' => '91.00', 'Credit' => 91, 'Denomination' => '1.00', 'NetPosition' => '-9.00'];

        return IgrosoftRound::create(['game_key' => 'tg_original_html', 'bet' => 9, 'win' => 51, 'feature' => true,
            'steps' => [['cmd' => 'start', 'req' => '{}', 'reply' => json_encode($start)]], 'created_at' => now()]);
    }

    public function test_init_carries_our_balance_in_credits_and_our_denominations(): void
    {
        [, , $s] = $this->igrosoftGame();
        $r = $this->send($s, 'init');
        $this->assertSame('init', $r['cmd']);
        $this->assertSame('100.00', $r['Amount']);
        $this->assertSame(10000, $r['Credit']);            // 1-cent credits
        $this->assertSame('0.01', $r['Denomination']);
        $this->assertSame(['1' => '0.01', '10' => '0.10', '100' => '1.00'], $r['Denominations']);
        $this->assertSame([1, 2, 3, 4, 5], $r['BetArray']);
        $this->assertSame(9, $r['LastLines']);
    }

    public function test_a_round_is_paid_at_the_spin_scaled_to_the_bet_and_shown_once_collected(): void
    {
        [, $player, $s] = $this->igrosoftGame();
        Cache::put('igrosoft:force:tg_original_html', $this->round()->id, 60);
        $this->send($s, 'init');

        // 10-cent credits, 2 a line, 9 lines: stake 1.80; win 51 × 2 = 102 credits = 10.20
        $r = $this->send($s, 'start', ['Denom' => 10, 'Bet' => 2, 'Lines' => 9]);
        $this->assertSame(18, $r['TotalBet']);
        $this->assertSame(102, $r['Win']);
        $this->assertSame(10, $r['LineWins'][0]['Win']);
        $this->assertSame(72, $r['BonusWins'][0]['Win']);
        $this->assertSame(0, $r['BonusWins'][1]['Win']);
        $this->assertSame(['Denom' => 10, 'Bet' => 2, 'Lines' => 9], $r['args']);
        $this->assertEqualsWithDelta(108.40, (float) $player->wallet->fresh()->balance, 0.001);   // paid already
        $this->assertSame(982, $r['Credit']);              // shown before the win: 98.20
        $this->assertGreaterThanOrEqual(3, $r['RiskCard'] & 15);   // our dealer card: 3 … K, so the pick can go either way
        $this->assertLessThanOrEqual(13, $r['RiskCard'] & 15);

        $f = $this->send($s, 'finish');
        $this->assertSame(1084, $f['Credit']);
        $this->assertSame('108.40', $f['Amount']);
    }

    public function test_fewer_lines_keep_their_own_line_wins_and_the_bonus_at_their_total_bet(): void
    {
        [, $player, $s] = $this->igrosoftGame();
        Cache::put('igrosoft:force:tg_original_html', $this->round()->id, 60);
        $this->send($s, 'init');

        // 3 lines at 1-cent credits: line 2 (5) kept, line 8 dropped, bonus Coef 4 × 3 = 12 → 17 credits
        $r = $this->send($s, 'start', ['Denom' => 1, 'Bet' => 1, 'Lines' => 3]);
        $this->assertSame(3, $r['TotalBet']);
        $this->assertSame(3, $r['LastLines']);
        $this->assertCount(1, $r['LineWins']);
        $this->assertSame(12, $r['BonusWins'][0]['Win']);
        $this->assertSame(17, $r['Win']);
        $this->assertEqualsWithDelta(100 - 0.03 + 0.17, (float) $player->wallet->fresh()->balance, 0.001);

        [$reply, $win] = IgrosoftProtocol::onLines(json_decode($this->round()->steps[0]['reply'], true), 9, 9);
        $this->assertSame(51, $win);   // on every line: the recording itself
    }

    public function test_risk_doubles_or_loses_the_round_win(): void
    {
        [$game, $player, $s] = $this->igrosoftGame();
        $round = $this->round();
        foreach ([true, false] as $wins) {
            $game->update(['reserve_percent' => 0]);
            Cache::put('igrosoft:force:tg_original_html', $round->id, 60);
            $this->send($s, 'init');
            $before = (float) $player->wallet->fresh()->balance;
            $this->send($s, 'start', ['Denom' => 1, 'Bet' => 1, 'Lines' => 9]);   // 51 credits = 0.51
            // the double-up's odds are SlotEngine::gamble's — forced each way here
            $this->mock(\App\Services\GamePlay\Engine\SlotEngine::class, fn ($m) => $m->shouldReceive('gamble')
                ->andReturn(['won' => $wins, 'before' => 0.51, 'after' => $wins ? 1.02 : 0.0, 'delta' => $wins ? 0.51 : -0.51]));
            $r = $this->send($s, 'risk', ['card' => 2]);
            $this->assertSame(51, $r['PrevWin']);
            $this->assertSame($wins ? 102 : 0, $r['Win']);
            $this->assertSame($wins ? 2 : 1, $r['Step']);
            $dealer = $r['Dealer'] & 15;
            $wins ? $this->assertGreaterThan($dealer, $r['Player'] & 15) : $this->assertLessThan($dealer, $r['Player'] & 15);
            $this->assertEqualsWithDelta($before - 0.09 + ($wins ? 1.02 : 0.0), (float) $player->wallet->fresh()->balance, 0.001);
            $f = $this->send($s, 'finish');
            $this->assertSame((int) round(($before - 0.09 + ($wins ? 1.02 : 0.0)) * 100), $f['Credit']);
            if (! $wins) {
                $this->assertArrayHasKey('error', $this->send($s, 'risk', ['card' => 1]));   // nothing left to risk
            }
        }
    }

    public function test_garages_key_meter_is_ours_a_key_for_exactly_two_bonus_symbols_up_to_nine(): void
    {
        [, , $s] = $this->igrosoftGame();
        $round = fn (array $reels, int $theirKeys) => IgrosoftRound::create(['game_key' => 'tg_original_html', 'bet' => 9, 'win' => 0, 'feature' => false,
            'steps' => [['cmd' => 'start', 'req' => '{}', 'reply' => json_encode(['args' => [], 'cmd' => 'start', 'TotalBet' => 9, 'Reels' => $reels,
                'Win' => 0, 'LineWins' => [], 'SuperKey' => $theirKeys, 'SuperKeyPresent' => true])]], 'created_at' => now()]);
        $two = $round([[0, 2, 3, 4, 5], [6, 7, 8, 1, 0], [3, 4, 5, 6, 7]], 7);
        $one = $round([[0, 2, 3, 4, 5], [6, 7, 8, 1, 2], [3, 4, 5, 6, 7]], 3);
        $this->send($s, 'init');
        $keys = [];
        foreach ([$two, $one, $two, ...array_fill(0, 9, $two)] as $r) {
            Cache::put('igrosoft:force:tg_original_html', $r->id, 60);
            $reply = $this->send($s, 'start', ['Denom' => 1, 'Bet' => 1, 'Lines' => 9]);
            $this->assertFalse($reply['SuperKeyPresent']);
            $keys[] = $reply['SuperKey'];
            $this->send($s, 'finish');
        }
        $this->assertSame([1, 1, 2, 3, 4, 5, 6, 7, 8, 9, 9, 9], $keys);
    }

    public function test_garages_counter_payout_is_kept_and_scaled_to_the_lines_played(): void
    {
        // recorded on 9 lines: a box of Coef 25 (225) and the counters' own payout (225 more)
        $reply = ['TotalBet' => 9, 'Win' => 450, 'LineWins' => [], 'Bonus1Wins' => [['Coef' => 25, 'Win' => 225], ['Coef' => 0, 'Win' => 0]],
            'Bonus1Accums' => [['Count' => 4, 'Value' => 72], ['Count' => 0, 'Value' => 0], ['Count' => 0, 'Value' => 0]]];
        $this->assertSame(450, IgrosoftProtocol::onLines($reply, 9, 9)[1]);
        [$three, $win] = IgrosoftProtocol::onLines($reply, 3, 9);
        $this->assertSame(75 + 75, $win);
        $this->assertSame(24, $three['Bonus1Accums'][0]['Value']);
    }

    public function test_a_bet_off_the_menu_or_over_the_balance_is_refused(): void
    {
        [, $player, $s] = $this->igrosoftGame();
        $this->round();
        $this->send($s, 'init');
        $this->assertArrayHasKey('error', $this->send($s, 'start', ['Denom' => 5, 'Bet' => 1, 'Lines' => 9]));
        $this->assertArrayHasKey('error', $this->send($s, 'start', ['Denom' => 1, 'Bet' => 7, 'Lines' => 9]));
        $this->assertArrayHasKey('error', $this->send($s, 'start', ['Denom' => 1, 'Bet' => 1, 'Lines' => 10]));
        $player->wallet->update(['balance' => 0.05]);
        $this->assertArrayHasKey('error', $this->send($s, 'start', ['Denom' => 1, 'Bet' => 1, 'Lines' => 9]));
        $this->assertEqualsWithDelta(0.05, (float) $player->wallet->fresh()->balance, 0.001);
    }
}
