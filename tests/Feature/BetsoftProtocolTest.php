<?php

namespace Tests\Feature;

use App\Enums\ClientProtocol;
use App\Models\BetsoftRound;
use App\Models\Game;
use App\Models\GameBank;
use App\Models\GameSession;
use App\Models\GameTemplate;
use App\Models\Shop;
use App\Models\User;
use App\Services\GamePlay\Betsoft\BetsoftLiveClient;
use App\Services\GamePlay\Betsoft\BetsoftMirror;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Betsoft rounds are recorded at the smallest coin: the replies are in coins, only
 * BALANCE is money. The player's clicks show what the round holds; free spins
 * chosen otherwise than recorded go on with some recorded so.
 */
class BetsoftProtocolTest extends TestCase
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
            'client_protocol' => ClientProtocol::Betsoft, 'default_denomination' => 1, 'bonus_config' => ['betsoft' => self::CONFIG]]);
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

    private const array CONFIG = ['game_key' => 'test_bs', 'bet' => 10, 'stake' => 10,
        'setup' => ['LASTHAND' => 'NO', 'POSSIBLE_LINES' => '10', 'IBETVALUES' => '0.01 0.02 0.1', 'DEFAULTNUMLINES' => '10']];

    /** @param list<array{0: string, 1: string}> $steps cmd, reply */
    private function round(int $win, array $steps, string $mode = ''): BetsoftRound
    {
        return BetsoftRound::create(['game_key' => 'test_bs', 'mode' => $mode, 'bet' => 10, 'win' => $win, 'feature' => count($steps) > 1,
            'steps' => array_map(fn (array $s) => ['cmd' => $s[0], 'req' => '', 'reply' => $s[1]], $steps), 'created_at' => now()]);
    }

    /** @return array<string, string> */
    private function send(GameSession $s, string $cmd, array $form = []): array
    {
        return BetsoftLiveClient::parse((string) $this->post("/betsoft/{$s->token}/spin", ['SID' => 'x', 'CMD' => $cmd] + $form)->assertOk()->getContent());
    }

    public function test_enter_serves_the_setup_with_our_balance(): void
    {
        [, $s] = $this->game();
        $r = $this->send($s, 'ENTER');
        $this->assertSame(['OK', '100', 'NO', '0.01 0.02 0.1', '0'], [$r['RESULT'], $r['BALANCE'], $r['LASTHAND'], $r['IBETVALUES'], $r['DEFCOIN']]);
    }

    public function test_a_round_pays_as_it_goes_at_the_players_coin(): void
    {
        [$player, $s] = $this->game();
        Cache::put('betsoft:force:test_bs', $this->round(120, [['spin', 'BALANCE=20&STATE=FREESPIN&COMPLEXWIN=20&FREESPIN=1'], ['next', 'BALANCE=120&STATE=MAIN&COMPLEXWIN=120&FREESPIN=0']])->id, 60);
        $a = $this->send($s, 'PLACEBET', ['BET' => '2|10|1']);
        $this->assertSame(['101', '20', 'FREESPIN'], [$a['BALANCE'], $a['COMPLEXWIN'], $a['STATE']]);   // 100 − 1 + 20 coins
        $this->assertSame('REQUEST_ERROR', $this->send($s, 'DOBONUS', ['CHOICE' => '1'])['RESULT']);
        $b = $this->send($s, 'DOBONUS');
        $this->assertSame(['111', '120', 'MAIN'], [$b['BALANCE'], $b['COMPLEXWIN'], $b['STATE']]);
        $this->assertWallet(111, $player);
        $this->assertSame('REQUEST_ERROR', $this->send($s, 'DOBONUS')['RESULT']);
        $this->assertSame('2', $this->send($s, 'ENTER')['DEFCOIN']);
    }

    public function test_other_lines_or_coins_are_refused(): void
    {
        [$player, $s] = $this->game();
        $this->round(0, [['spin', 'BALANCE=0&STATE=MAIN']]);
        foreach (['0|5|1', '0|10|2', '3|10|1', ''] as $bet) {
            $this->assertSame('REQUEST_ERROR', $this->send($s, 'PLACEBET', ['BET' => $bet])['RESULT']);
        }
        $this->assertWallet(100, $player);
    }

    public function test_clicked_icons_show_the_finds_where_the_player_clicked(): void
    {
        [$player, $s] = $this->game();
        $spin = 'BALANCE=0&STATE=2&CLICKMEPOS=6|8|0&CHOICEHISTORY=-1|-1|-1';
        Cache::put('betsoft:force:test_bs', $this->round(90, [['spin', $spin], ['pick:0', 'BALANCE=30&STATE=2&CLICKMEPOS=6|8|0&CHOICEHISTORY=-1|-1|30'],
            ['pick:8', 'BALANCE=90&STATE=0&CLICKMEPOS=6|8|0&CHOICEHISTORY=-1|60|30']])->id, 60);
        $this->send($s, 'PLACEBET', ['BET' => '0|10|1']);
        $this->assertSame('30|-1|-1', $this->send($s, 'DOBONUS', ['CHOICE' => '6'])['CHOICEHISTORY']);
        $this->assertSame('REQUEST_ERROR', $this->send($s, 'DOBONUS', ['CHOICE' => '6'])['RESULT']);
        $this->assertSame('30|-1|60', $this->send($s, 'DOBONUS', ['CHOICE' => '0'])['CHOICEHISTORY']);
        $this->assertWallet(100.8, $player);
    }

    public function test_dug_holes_show_the_finds_where_the_player_dug(): void
    {
        [, $s] = $this->game();
        Cache::put('betsoft:force:test_bs', $this->round(70, [['spin', 'BALANCE=0&STATE=1'], ['pick:4', 'BALANCE=30&STATE=1&GOLDPAY=30&GHIST=-1|-1|-1|-1|30|-1&TGWIN=30'],
            ['pick:2', 'BALANCE=70&STATE=0&GOLDPAY=40&GHIST=-1|-1|40|-1|30|-1&TGWIN=70']])->id, 60);
        $this->send($s, 'PLACEBET', ['BET' => '0|10|1']);
        $this->assertSame('30|-1|-1|-1|-1|-1', $this->send($s, 'DOBONUS', ['CHOICE' => '0'])['GHIST']);
        $this->assertSame('REQUEST_ERROR', $this->send($s, 'DOBONUS', ['CHOICE' => '0'])['RESULT']);
        $this->assertSame('30|-1|-1|-1|-1|40', $this->send($s, 'DOBONUS', ['CHOICE' => '5'])['GHIST']);
    }

    public function test_the_fighter_chosen_fights(): void
    {
        [$player, $s] = $this->game();
        $spin = ['spin', 'BALANCE=50&STATE=FS2&USER_SELECTION=0&COMPLEXWIN=50'];
        $this->round(90, [$spin, ['fs:2', 'BALANCE=90&STATE=MAIN&USER_SELECTION=2&COMPLEXWIN=90']]);
        Cache::put('betsoft:force:test_bs', $this->round(60, [$spin, ['fs:1', 'BALANCE=60&STATE=MAIN&USER_SELECTION=1&COMPLEXWIN=60']])->id, 60);
        $this->send($s, 'PLACEBET', ['BET' => '0|10|1']);
        $this->assertSame('REQUEST_ERROR', $this->send($s, 'DOBONUS')['RESULT']);
        $r = $this->send($s, 'DOBONUS', ['CHOICE' => '2']);
        $this->assertSame(['2', '90'], [$r['USER_SELECTION'], $r['COMPLEXWIN']]);
        $this->assertSame('100.8', $r['BALANCE']);
        $this->assertWallet(100.8, $player);
    }

    public function test_the_gophers_icons_pay_where_the_player_clicked(): void
    {
        [, $s] = $this->game();
        Cache::put('betsoft:force:test_bs', $this->round(19, [['spin', 'BALANCE=0&GOPHER=8&CLICKMEICONS=2|6|14&STATE=2'],
            ['pick:2', 'BALANCE=6&CLICKMEHISTORY=2,6|-1|-1&STATE=2&CLICKMEPAY=6'], ['pick:6', 'BALANCE=15&CLICKMEHISTORY=2,6|6,9|-1&STATE=2&CLICKMEPAY=9'],
            ['pick:14', 'BALANCE=19&CLICKMEHISTORY=2,6|6,9|14,4&STATE=0&CLICKMEPAY=4']])->id, 60);
        $this->send($s, 'PLACEBET', ['BET' => '0|10|1']);
        $this->assertSame('REQUEST_ERROR', $this->send($s, 'DOBONUS', ['CHOICE' => '1'])['RESULT']);
        $this->assertSame('14,6|-1|-1', $this->send($s, 'DOBONUS', ['CHOICE' => '14'])['CLICKMEHISTORY']);
        $this->assertSame('REQUEST_ERROR', $this->send($s, 'DOBONUS', ['CHOICE' => '14'])['RESULT']);
        $this->assertSame('14,6|2,9|-1', $this->send($s, 'DOBONUS', ['CHOICE' => '2'])['CLICKMEHISTORY']);
        $this->assertSame('14,6|2,9|6,4', $this->send($s, 'DOBONUS', ['CHOICE' => '6'])['CLICKMEHISTORY']);
    }

    public function test_free_spins_chosen_otherwise_go_on_with_some_recorded_so(): void
    {
        [$player, $s] = $this->game();
        $r = $this->round(60, [['spin', 'BALANCE=10&STATE=FS_SELECT&COMPLEXWIN=10&TOTALPAYOUT=10&STOPREEL=1,1'], ['fs:0', 'BALANCE=60&STATE=MAIN&COMPLEXWIN=60']]);
        $this->round(240, [['spin', 'BALANCE=40&STATE=FS_SELECT&COMPLEXWIN=40'], ['fs:2', 'BALANCE=240&STATE=MAIN&COMPLEXWIN=240&TOTALPAYOUT=240&STOPREEL=2,2']]);
        Cache::put('betsoft:force:test_bs', $r->id, 60);
        $this->send($s, 'PLACEBET', ['BET' => '1|10|1']);
        $b = $this->send($s, 'FSTYPECHOICE', ['FSTYPE' => '2']);
        $this->assertSame(['210', '210', '1,1', '104'], [$b['COMPLEXWIN'], $b['TOTALPAYOUT'], $b['STOPREEL'], $b['BALANCE']]);   // its own 10 coins + 200, at 0.02
        $this->assertWallet(104, $player);
    }

    public function test_golden_keys_stay_with_the_player_per_coin(): void
    {
        [, $s] = $this->game();
        $this->round(0, [['spin', 'BALANCE=0&STATE=0&KEYS=1']]);
        $this->round(0, [['spin', 'BALANCE=0&STATE=0&KEYS=2']], 'keys:1');
        $this->assertSame('1', $this->send($s, 'PLACEBET', ['BET' => '0|10|1'])['KEYS']);
        $this->assertSame('2', $this->send($s, 'PLACEBET', ['BET' => '0|10|1'])['KEYS']);
        $this->assertSame('1', $this->send($s, 'PLACEBET', ['BET' => '1|10|1'])['KEYS']);
    }

    public function test_a_win_may_be_doubled_again_and_again_all_or_half(): void
    {
        [$player, $s] = $this->game();
        $s->game->template->update(['has_gamble' => true, 'gamble_win_chance' => 1]);   // always won
        $round = $this->round(15, [['spin', 'BALANCE=15&COMPLEXWIN=15&GAMBLE=ALL&DUPP=15,7|30,14&STATE=MAIN']]);
        Cache::put('betsoft:force:test_bs', $round->id, 60);
        $r = $this->send($s, 'PLACEBET', ['BET' => '2|10|1']);
        $this->assertSame(['ALL', '15,7|30,14', '100.5'], [$r['GAMBLE'], $r['DUPP'], $r['BALANCE']]);
        $r = $this->send($s, 'DOUBLEUP', ['CHOICE' => 'HEADS', 'GAMBLE' => 'HALF']);
        $this->assertSame(['TRUE', 'HEADS', '22,11|44,22', '101.2'], [$r['DUWIN'], $r['COIN'], $r['DUPP'], $r['BALANCE']]);
        $this->assertWallet(101.2, $player);
        GameBank::query()->update(['slots' => 0]);   // nothing to pay with: lost
        $r = $this->send($s, 'DOUBLEUP', ['CHOICE' => 'HEADS', 'GAMBLE' => 'ALL']);
        $this->assertSame(['FALSE', 'TAILS', '0,0|0,0', '99'], [$r['DUWIN'], $r['COIN'], $r['DUPP'], $r['BALANCE']]);
        $this->assertWallet(99, $player);
        $this->assertSame('REQUEST_ERROR', $this->send($s, 'DOUBLEUP', ['CHOICE' => 'HEADS', 'GAMBLE' => 'ALL'])['RESULT']);
    }

    public function test_no_double_up_is_offered_where_the_gamble_is_off(): void
    {
        [, $s] = $this->game();
        $s->game->template->update(['has_gamble' => false]);
        Cache::put('betsoft:force:test_bs', $this->round(15, [['spin', 'BALANCE=15&COMPLEXWIN=15&GAMBLE=ALL&DUPP=15,7|30,14&STATE=MAIN']])->id, 60);
        $this->assertArrayNotHasKey('GAMBLE', $this->send($s, 'PLACEBET', ['BET' => '2|10|1']));
        $this->assertSame('REQUEST_ERROR', $this->send($s, 'DOUBLEUP', ['CHOICE' => 'HEADS', 'GAMBLE' => 'ALL'])['RESULT']);
    }

    public function test_numbered_files_expand(): void
    {
        $this->assertSame(['a_0.png', 'a_1.png', 'a_2.png'], BetsoftMirror::expand('a_{0-2}.png'));
    }
}
