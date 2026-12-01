<?php

namespace Tests\Feature;

use App\Enums\ClientProtocol;
use App\Models\Game;
use App\Models\GameBank;
use App\Models\GameSession;
use App\Models\GameTemplate;
use App\Models\PlaysonRound;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Playson replies are recorded at the game's smallest coin and served at the
 * player's: money attributes × coin / recorded coin, the balance ours — the
 * round's win paid once, at the paid spin; free spins / Hold-and-Win rounds
 * follow, unpaid.
 */
class PlaysonProtocolTest extends TestCase
{
    use RefreshDatabase;

    private const string CONNECT = '<server command="connect" session="99999999999" rnd="1" status="ok"><extra><stakeIncrement>1,2,5,10</stakeIncrement><defaultBet>0</defaultBet></extra><user currency-id="" is_test="false" type="real"/><user_new cash="10000"/><game name="testgame"/></server>';

    private const string RECONNECT = '<server command="reconnect" session="99999999999" rnd="1" status="ok"><state current_state="idle"/><config><slot><paylines><payline id="1" path="1,1,1"/></paylines></slot></config><extra><stakeIncrement>1,2,5,10</stakeIncrement></extra><user_new cash="10000"/></server>';

    /** @return array{0: Game, 1: User, 2: GameSession} */
    private function playsonGame(bool $choice = false): array
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $shop = Shop::create(['name' => 'A', 'slug' => 'a', 'frontend' => 'default', 'currency' => 'EUR',
            'rtp_percent' => 96, 'max_win_multiplier' => 5000, 'player_limit' => 100000]);
        GameBank::create(['shop_id' => $shop->id, 'currency' => 'EUR', 'slots' => 100000]);
        $tpl = GameTemplate::create([
            'code' => 'TestPlayson', 'title' => 'Test Playson', 'engine' => 'internal', 'device' => 'both', 'bank_type' => 'slots',
            'client_protocol' => ClientProtocol::Playson, 'default_denomination' => 1,
            'bonus_config' => ['playson' => ['game_key' => 'testgame_ps_html', 'game' => 'testgame', 'mult' => 10, 'record_coin' => 1,
                'coins' => [1, 2, 5, 10], 'choice' => $choice, 'connect' => self::CONNECT, 'reconnect' => self::RECONNECT]],
        ]);
        // bets 0.10 … 1.00 = coins 1 … 10 × 10 lines
        $game = Game::create(['shop_id' => $shop->id, 'template_id' => $tpl->id, 'bank_type' => 'slots', 'denomination' => 1,
            'is_visible' => true, 'bet_options' => [0.1, 0.2, 0.5, 1], 'rtp_percent' => 96, 'max_win_multiplier' => 5000]);
        $player = User::factory()->create(['shop_id' => $shop->id, 'currency' => 'EUR']);
        $player->assignRole('user');
        $player->wallet->update(['balance' => 100]);
        $session = GameSession::create(['user_id' => $player->id, 'game_id' => $game->id, 'token' => 'ps'.uniqid(), 'is_active' => true]);

        return [$game, $player, $session];
    }

    private function send(GameSession $s, string $command, string $inner = ''): string
    {
        return (string) $this->call('POST', "/playson/{$s->token}/engine?r=1&gid=testgame", [], [], [], ['CONTENT_TYPE' => 'text/plain'],
            "<client session=\"1\" rnd=\"2\" command=\"{$command}\">{$inner}</client>")->assertOk()->getContent();
    }

    private static function attr(string $xml, string $el, string $attr): ?string
    {
        return preg_match('/<'.$el.'\b[^>]*\s'.preg_quote($attr, '/').'="([^"]*)"/', $xml, $m) ? $m[1] : null;
    }

    /** A recorded reply: state, wins, and the balance it left. */
    private static function reply(string $command, string $state, int $userCash, int $cash, int $win, string $status = 'ok', string $extra = ''): string
    {
        return "<server command=\"{$command}\" session=\"99999999999\" rnd=\"1\" status=\"{$status}\"><state current_state=\"{$state}\"/>"
            .'<wins>'.($win > 0 ? "<win line=\"1\" comb=\"1\" cash=\"{$win}\" offsets=\"0,1,2\"/>" : '').'</wins>'
            ."<game usercash=\"{$userCash}\" line-bet=\"1\" cash-bet=\"10\" cash-win=\"{$win}\" bonus_games=\"0\" reel_set=\"1\"/>{$extra}<user_new cash=\"{$cash}\"/></server>";
    }

    public function test_connect_and_reconnect_carry_our_balance_currency_and_coins(): void
    {
        [, , $s] = $this->playsonGame();
        $c = $this->send($s, 'connect');
        $this->assertSame('10000', self::attr($c, 'user_new', 'cash'));
        $this->assertSame('EUR', self::attr($c, 'user', 'currency-id'));
        $this->assertStringContainsString('<stakeIncrement>1,2,5,10</stakeIncrement>', $c);

        $r = $this->send($s, 'reconnect');
        $this->assertStringContainsString('current_state="idle"', $r);
        $this->assertSame('10000', self::attr($r, 'user_new', 'cash'));
        $this->assertStringContainsString('<payline id="1"', $r);
    }

    public function test_a_round_with_free_spins_is_paid_at_the_spin_and_served_scaled(): void
    {
        [, $player, $s] = $this->playsonGame();
        // recorded at coin 1 (bet 10) from 5000: the spin wins 20 and awards free spins (+30, +50)
        $round = PlaysonRound::create(['game_key' => 'testgame_ps_html', 'bet_cents' => 10, 'win_cents' => 100, 'feature' => true,
            'start_credit' => 5000, 'steps' => [
                ['cmd' => 'bet', 'req' => '', 'reply' => self::reply('bet', 'fs', 5000, 5010, 20)],
                ['cmd' => 'bet', 'req' => '', 'reply' => self::reply('bet', 'fs', 5010, 5040, 30)],
                ['cmd' => 'bet', 'req' => '', 'reply' => self::reply('bet', 'idle', 5040, 5090, 50)],
            ]]);
        Cache::put('playson:force:testgame_ps_html', $round->id, 60);
        $this->send($s, 'reconnect');

        // at coin 5 (bet 0.50, × 5): stake taken, whole win (5.00) paid at once
        $r = $this->send($s, 'bet', '<bet cash="5"></bet><debug user_cash="10000" bet_cash="50"></debug>');
        $this->assertEquals(104.5, (float) $player->wallet->fresh()->balance);
        $this->assertSame('100', self::attr($r, 'win', 'cash'));
        $this->assertSame('100', self::attr($r, 'game', 'cash-win'));
        $this->assertSame('50', self::attr($r, 'game', 'cash-bet'));
        $this->assertSame('5', self::attr($r, 'game', 'line-bet'));
        $this->assertSame('10000', self::attr($r, 'game', 'usercash'));   // ours before the bet
        $this->assertSame('10050', self::attr($r, 'user_new', 'cash'));   // 100 − 0.50 + 1.00, as the recording showed it

        $r = $this->send($s, 'bet', '<bet cash="5"></bet>');   // free spin: nothing taken
        $this->assertSame('10200', self::attr($r, 'user_new', 'cash'));
        $this->assertSame('150', self::attr($r, 'win', 'cash'));
        $r = $this->send($s, 'bet', '<bet cash="5"></bet>');   // the last: our real balance
        $this->assertSame('10450', self::attr($r, 'user_new', 'cash'));
        $this->assertEquals(104.5, (float) $player->wallet->fresh()->balance);

        // round over: the next bet is a new paid one
        Cache::put('playson:force:testgame_ps_html', $round->id, 60);
        $this->send($s, 'bet', '<bet cash="1"></bet>');
        $this->assertEquals(104.4 + 1.0, round((float) $player->wallet->fresh()->balance, 2));
    }

    public function test_hold_and_win_rounds_follow_the_bet(): void
    {
        [, $player, $s] = $this->playsonGame();
        $bonus = fn (int $win, int $left) => "<bonus bet=\"10\" win=\"{$win}\" spins_left=\"{$left}\"><before_collect bonus_pos=\"2,3\" bonus_tb=\"1,2\"/></bonus>";
        $round = PlaysonRound::create(['game_key' => 'testgame_ps_html', 'bet_cents' => 10, 'win_cents' => 60, 'feature' => true,
            'start_credit' => 1000, 'steps' => [
                ['cmd' => 'bet', 'req' => '', 'reply' => self::reply('bet', 'bonus', 1000, 990, 0, 'bonus', $bonus(0, 3))],
                ['cmd' => 'bonus', 'req' => '<action round="1"></action>', 'reply' => self::reply('bonus', 'bonus', 990, 990, 0, 'bonus', $bonus(0, 2))],
                ['cmd' => 'bonus', 'req' => '<action round="2"></action>', 'reply' => self::reply('bonus', 'idle', 990, 1050, 0, 'bet', $bonus(60, 0))],
            ]]);
        Cache::put('playson:force:testgame_ps_html', $round->id, 60);

        $r = $this->send($s, 'bet', '<bet cash="2"></bet>');
        $this->assertSame('bonus', self::attr($r, 'server', 'status'));
        $this->assertSame('20', self::attr($r, 'bonus', 'bet'));
        $this->assertSame('1,2', self::attr($r, 'before_collect', 'bonus_tb'));   // × the bet: not money
        $this->assertSame('9980', self::attr($r, 'user_new', 'cash'));
        $this->send($s, 'bonus', '<action round="1"></action>');
        $r = $this->send($s, 'bonus', '<action round="2"></action>');
        $this->assertSame('120', self::attr($r, 'bonus', 'win'));
        $this->assertSame('10100', self::attr($r, 'user_new', 'cash'));
        $this->assertEquals(101, (float) $player->wallet->fresh()->balance);

        // no round in play: a bonus request is refused
        $this->assertSame('error', self::attr($this->send($s, 'bonus', '<action round="3"></action>'), 'server', 'status'));
    }

    public function test_a_bet_beyond_the_balance_or_off_the_coin_list_is_refused(): void
    {
        [, $player, $s] = $this->playsonGame();
        PlaysonRound::create(['game_key' => 'testgame_ps_html', 'bet_cents' => 10, 'win_cents' => 0, 'feature' => false,
            'start_credit' => 1000, 'steps' => [['cmd' => 'bet', 'req' => '', 'reply' => self::reply('bet', 'idle', 1000, 990, 0)]]]);
        $this->assertStringContainsString('BET_INVALID', $this->send($s, 'bet', '<bet cash="3"></bet>'));
        $player->wallet->update(['balance' => 0.5]);
        $this->assertStringContainsString('NOT_ENOUGH_MONEY', $this->send($s, 'bet', '<bet cash="10"></bet>'));
        $this->assertEquals(0.5, (float) $player->wallet->fresh()->balance);
    }

    public function test_another_free_spins_choice_carries_on_with_a_round_recorded_with_it(): void
    {
        [, $player, $s] = $this->playsonGame(true);
        $choiceStep = fn (int $type, int $cash) => ['cmd' => 'freespin', 'req' => "<freespin type=\"{$type}\"></freespin>",
            'reply' => self::reply('freespin', 'fs', $cash, $cash, 0, 'ok', "<freespin type=\"{$type}\"/>")];
        $trigger = ['cmd' => 'bet', 'req' => '', 'reply' => self::reply('bet', 'fs_choice', 1000, 1010, 20)];
        // recorded with 601: free spins pay 30; with 603 (another round): they pay 200
        $a = PlaysonRound::create(['game_key' => 'testgame_ps_html', 'bet_cents' => 10, 'win_cents' => 50, 'feature' => true, 'choice' => 601,
            'start_credit' => 1000, 'steps' => [$trigger, $choiceStep(601, 1010), ['cmd' => 'bet', 'req' => '', 'reply' => self::reply('bet', 'idle', 1010, 1040, 30)]]]);
        PlaysonRound::create(['game_key' => 'testgame_ps_html', 'bet_cents' => 10, 'win_cents' => 210, 'feature' => true, 'choice' => 603,
            'start_credit' => 3000, 'steps' => [['cmd' => 'bet', 'req' => '', 'reply' => self::reply('bet', 'fs_choice', 3000, 2990, 0)],
                $choiceStep(603, 2990), ['cmd' => 'bet', 'req' => '', 'reply' => self::reply('bet', 'idle', 2990, 3200, 210)]]]);
        Cache::put('playson:force:testgame_ps_html', $a->id, 60);

        $this->send($s, 'bet', '<bet cash="1"></bet>');   // 100 − 0.10 + 0.50 (round a's whole win)
        $this->assertEquals(100.4, round((float) $player->wallet->fresh()->balance, 2));
        $r = $this->send($s, 'freespin', '<freespin type="603"></freespin>');
        $this->assertSame('603', self::attr($r, 'freespin', 'type'));
        // the rest of round b pays 2.10 instead of a's 0.30
        $this->assertEquals(102.2, round((float) $player->wallet->fresh()->balance, 2));
        $this->assertSame('10010', self::attr($r, 'user_new', 'cash'));   // as shown before the choice
        $r = $this->send($s, 'bet', '<bet cash="1"></bet>');
        $this->assertSame('210', self::attr($r, 'win', 'cash'));
        $this->assertSame('10220', self::attr($r, 'user_new', 'cash'));
    }
}
