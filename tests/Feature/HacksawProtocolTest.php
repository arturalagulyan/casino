<?php

namespace Tests\Feature;

use App\Enums\ClientProtocol;
use App\Models\Game;
use App\Models\GameBank;
use App\Models\GameSession;
use App\Models\GameTemplate;
use App\Models\HacksawRound;
use App\Models\Shop;
use App\Models\User;
use App\Services\GamePlay\Protocol\HacksawProtocol;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Hacksaw rounds are recorded at the smallest bet level (10 cents) and served × the
 * player's bet level / 10; the win is paid at the bet, shown when the win
 * presentation is confirmed (`wfwpc`), and a bought bonus game costs its multiplier.
 */
class HacksawProtocolTest extends TestCase
{
    use RefreshDatabase;

    private const array AUTH = ['gameId' => '1348', 'betLevels' => ['10', '20', '50', '100'], 'defaultBetLevel' => '10',
        'bonusGames' => [['bonusGameId' => 'freespins', 'betCostMultiplier' => '100', 'expectedRtp' => 96.3]], 'rm' => '96'];

    /** @return array{0: Game, 1: User, 2: GameSession} */
    private function hsGame(): array
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $shop = Shop::create(['name' => 'A', 'slug' => 'a', 'frontend' => 'default', 'currency' => 'EUR',
            'rtp_percent' => 96, 'max_win_multiplier' => 5000, 'player_limit' => 100000]);
        GameBank::create(['shop_id' => $shop->id, 'currency' => 'EUR', 'slots' => 100000]);
        $tpl = GameTemplate::create([
            'code' => 'TestHacksaw', 'title' => 'Test Hacksaw', 'engine' => 'internal', 'device' => 'both', 'bank_type' => 'slots',
            'client_protocol' => ClientProtocol::Hacksaw, 'default_denomination' => 1,
            'bonus_config' => ['hacksaw' => ['game_key' => 'test_hs', 'game' => 'test_hs', 'game_id' => 1348, 'bet' => 10, 'stake' => 10,
                'auth' => self::AUTH, 'game_info' => ['statusCode' => '0', 'statusMessage' => '', 'data' => ['reelSets' => []]],
                'modes' => ['freespins' => 100], 'modes_recorded' => ['freespins']]],
        ]);
        $game = Game::create(['shop_id' => $shop->id, 'template_id' => $tpl->id, 'bank_type' => 'slots', 'denomination' => 1,
            'is_visible' => true, 'bet_options' => [0.1, 0.2, 0.5, 1], 'rtp_percent' => 96, 'max_win_multiplier' => 5000]);
        $player = User::factory()->create(['shop_id' => $shop->id, 'currency' => 'EUR']);
        $player->assignRole('user');
        $player->wallet->update(['balance' => 100]);
        $session = GameSession::create(['user_id' => $player->id, 'game_id' => $game->id, 'token' => 'hs'.uniqid(), 'is_active' => true]);

        return [$game, $player, $session];
    }

    /** A recorded round: bet 10 at Betboy balance 10000, `$win` cents shown on two events. */
    private function round(int $win, string $mode = '', int $cost = 10): HacksawRound
    {
        $events = [['et' => 2, 'etn' => 'reveal', 'en' => '0', 'ba' => '0', 'bc' => '0', 'wa' => (string) intdiv($win, 2), 'wc' => '0', 'awa' => (string) intdiv($win, 2), 'awc' => '0',
            'c' => ['actions' => [['at' => 'gridwin', 'data' => ['winAmount' => (string) intdiv($win, 2), 'symbol' => '2', 'count' => '3', 'mask' => '1100']]], 'reelSet' => 'default', 'stops' => ['5', '7']]],
            ['et' => 2, 'etn' => 'fs_reveal', 'en' => '0', 'ba' => '0', 'bc' => '0', 'wa' => (string) ($win - intdiv($win, 2)), 'wc' => '0', 'awa' => (string) $win, 'awc' => '0',
                'c' => ['actions' => [['at' => 'collect', 'data' => ['collectedCash' => (string) ($win - intdiv($win, 2)), 'p' => '27']]]]]];
        $bal = fn (int $b) => ['currencyCode' => 'NAN', 'balance' => (string) $b, 'realBalance' => null, 'bonusBalance' => null];
        $steps = [['cmd' => 'bet', 'req' => '{}', 'reply' => json_encode(['round' => ['status' => $win > 0 ? 'wfwpc' : 'completed', 'jackpotWin' => null, 'roundId' => '7', 'possibleActions' => [], 'events' => $events],
            'statusCode' => 0, 'statusMessage' => '', 'accountBalance' => $bal(10000 - $cost)])]];
        if ($win > 0) {
            $steps[] = ['cmd' => 'win_presentation_complete', 'req' => '{}', 'reply' => json_encode(['round' => ['status' => 'completed', 'jackpotWin' => null, 'roundId' => '7', 'possibleActions' => [], 'events' => []],
                'statusCode' => 0, 'statusMessage' => '', 'accountBalance' => $bal(10000 - $cost + $win)])];
        }

        return HacksawRound::create(['game_key' => 'test_hs', 'mode' => $mode, 'bet' => $cost, 'win' => $win, 'feature' => $mode !== '', 'steps' => $steps, 'created_at' => now()]);
    }

    /** A recorded round with a choice (Le Pharaoh): `$prefix` won before it, `$action` taken, `$rest` won after. */
    private function choiceRound(int $prefix, string $action, int $rest, string $mode = ''): HacksawRound
    {
        $bal = fn (int $b) => ['currencyCode' => 'NAN', 'balance' => (string) $b, 'realBalance' => null, 'bonusBalance' => null];
        $ev = fn (string $etn, int $awa, array $c = []) => ['et' => 2, 'etn' => $etn, 'en' => '0', 'ba' => '0', 'bc' => '0', 'wa' => '0', 'wc' => '0', 'awa' => (string) $awa, 'awc' => '0', 'c' => $c];
        $reply = fn (string $status, array $actions, array $events, int $b) => json_encode(['round' => ['status' => $status, 'jackpotWin' => null, 'roundId' => '7',
            'possibleActions' => $actions, 'events' => $events], 'statusCode' => 0, 'statusMessage' => '', 'accountBalance' => $bal($b)]);
        $steps = [
            ['cmd' => 'bet', 'req' => '{}', 'reply' => $reply('started', ['fs', 'lives'], [$ev('reveal', $prefix), $ev('pick', $prefix, ['choice' => 'bonus'])], 9990)],
            ['cmd' => $action, 'req' => '{}', 'reply' => $reply('wfwpc', [], [$ev('feature_enter', $prefix, ['bonusFeatureWon' => $action]), $ev('fs_reveal', $prefix + $rest)], 9990)],
            ['cmd' => 'win_presentation_complete', 'req' => '{}', 'reply' => $reply('completed', [], [], 9990 + $prefix + $rest)],
        ];

        return HacksawRound::create(['game_key' => 'test_hs', 'mode' => $mode, 'bet' => 10, 'win' => $prefix + $rest, 'feature' => true, 'steps' => $steps, 'created_at' => now()]);
    }

    /** @return array<string, mixed> */
    private function send(GameSession $s, string $path, array $body = []): array
    {
        $r = $this->call('POST', "/hacksaw/{$s->token}/{$path}", [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($body))->assertOk();

        return (array) json_decode((string) $r->getContent(), true);
    }

    public function test_authenticate_serves_the_recorded_setup_with_our_balance(): void
    {
        [, , $s] = $this->hsGame();
        $a = $this->send($s, 'play/authenticate', ['seq' => 1, 'gameId' => 1348]);
        $this->assertSame(0, $a['statusCode']);
        $this->assertSame(['10', '20', '50', '100'], $a['betLevels']);
        $this->assertSame('10000', $a['accountBalance']['balance']);
        $this->assertSame('EUR', $a['accountBalance']['currencyCode']);
        $this->assertNull($a['roundStatus']);
        $info = json_decode((string) $this->get("/hacksaw/{$s->token}/meta/gameInfo?gameId=1348")->assertOk()->getContent(), true);
        $this->assertSame(['reelSets' => []], $info['data']);
    }

    public function test_a_bet_is_served_scaled_and_paid_with_the_win_shown_after_the_presentation(): void
    {
        [, $player, $s] = $this->hsGame();
        $r = $this->round(30);
        Cache::put('hacksaw:force:test_hs', $r->id, 60);
        $this->send($s, 'play/authenticate');
        $b = $this->send($s, 'play/bet', ['seq' => 2, 'bets' => [['betAmount' => '50']]]);
        $this->assertSame('wfwpc', $b['round']['status']);
        $ev = $b['round']['events'];
        $this->assertSame('75', $ev[0]['wa']);
        $this->assertSame('150', $ev[1]['awa']);
        $this->assertSame('75', $ev[0]['c']['actions'][0]['data']['winAmount']);
        $this->assertSame('75', $ev[1]['c']['actions'][0]['data']['collectedCash']);
        $this->assertSame('5', $ev[0]['c']['stops'][0]);          // not money
        $this->assertSame('9950', $b['accountBalance']['balance']);   // 100.00 − 0.50, the win not shown yet
        $this->assertEqualsWithDelta(101.0, (float) $player->wallet->fresh()->balance, 1e-9);    // paid at the bet
        $c = $this->send($s, 'play/bet', ['seq' => 3, 'roundId' => $b['round']['roundId'], 'continueInstructions' => ['action' => 'win_presentation_complete']]);
        $this->assertSame('completed', $c['round']['status']);
        $this->assertSame('10100', $c['accountBalance']['balance']);
    }

    public function test_a_bought_bonus_game_costs_its_multiplier_and_comes_from_its_library(): void
    {
        [, $player, $s] = $this->hsGame();
        $this->round(0);
        $this->round(2000, 'freespins', 1000);
        $this->send($s, 'play/authenticate');
        $b = $this->send($s, 'play/bet', ['bets' => [['betAmount' => '20', 'buyBonus' => 'freespins']]]);
        $this->assertSame('4000', $b['round']['events'][1]['awa']);
        $this->assertSame('8000', $b['accountBalance']['balance']);   // 100.00 − 20.00, the win not shown yet
        $this->assertEqualsWithDelta(120.0, (float) $player->wallet->fresh()->balance, 1e-9);
    }

    public function test_a_choice_taken_the_other_way_goes_on_with_a_round_recorded_down_that_branch(): void
    {
        [, $player, $s] = $this->hsGame();
        $r = $this->choiceRound(4, 'fs', 100);
        $this->choiceRound(0, 'lives', 60, 'freespins');
        Cache::put('hacksaw:force:test_hs', $r->id, 60);
        $this->send($s, 'play/authenticate');
        $b = $this->send($s, 'play/bet', ['bets' => [['betAmount' => '50']]]);
        $this->assertSame('started', $b['round']['status']);
        $this->assertSame('9950', $b['accountBalance']['balance']);
        $this->assertEqualsWithDelta(104.70, (float) $player->wallet->fresh()->balance, 1e-9);   // the drawn round's 5.20, paid at the bet
        $c = $this->send($s, 'play/bet', ['roundId' => $b['round']['roundId'], 'continueInstructions' => ['action' => 'lives']]);
        $this->assertSame('lives', $c['round']['events'][0]['c']['bonusFeatureWon']);
        $this->assertSame('20', $c['round']['events'][0]['awa']);    // this round's 0.20 so far
        $this->assertSame('320', $c['round']['events'][1]['awa']);   // + the lives round's 3.00
        $this->assertSame('9950', $c['accountBalance']['balance']);
        $this->assertEqualsWithDelta(102.70, (float) $player->wallet->fresh()->balance, 1e-9);   // 5.00 − 3.00 taken back
        $d = $this->send($s, 'play/bet', ['roundId' => $b['round']['roundId'], 'continueInstructions' => ['action' => 'win_presentation_complete']]);
        $this->assertSame('completed', $d['round']['status']);
        $this->assertSame('10270', $d['accountBalance']['balance']);   // 100.00 − 0.50 + 3.20
    }

    public function test_bad_bets_and_actions_are_refused(): void
    {
        [, $player, $s] = $this->hsGame();
        $this->round(0);
        $this->send($s, 'play/authenticate');
        $this->assertSame(9, $this->send($s, 'play/bet', ['bets' => [['betAmount' => '15']]])['statusCode']);
        $this->assertSame(9, $this->send($s, 'play/bet', ['bets' => [['betAmount' => '10', 'buyBonus' => 'nope']]])['statusCode']);
        $player->wallet->update(['balance' => 0.05]);
        $this->assertSame(3, $this->send($s, 'play/bet', ['bets' => [['betAmount' => '10']]])['statusCode']);
        $this->assertSame(['10', '20', '50', '100'], array_map('strval', HacksawProtocol::scale(['betLevels' => ['10', '20', '50', '100']], 1.0)['betLevels']));
    }

    public function test_fields_named_like_money_that_are_not_are_found_and_left_unscaled(): void
    {
        $events = [['etn' => 'epic_drop', 'wa' => '40', 'awa' => '40', 'c' => ['actions' => [
            ['at' => 'add', 'data' => ['c' => '1', 'm' => '2']],
            ['at' => 'win', 'data' => ['winAmount' => '400']],
            ['at' => 'gridwin', 'data' => ['winAmount' => '40', 'symbol' => '3']]]]]];
        $round = new HacksawRound(['steps' => [['cmd' => 'bet', 'req' => '{}', 'reply' => json_encode(['round' => ['events' => $events]])]]]);
        $this->assertSame(['win.winAmount'], HacksawProtocol::notMoney([$round]));
        $out = HacksawProtocol::scaleEvents($events, 3.0, ['win.winAmount']);
        $this->assertSame('120', $out[0]['wa']);
        $this->assertSame('400', $out[0]['c']['actions'][1]['data']['winAmount']);
        $this->assertSame('120', $out[0]['c']['actions'][2]['data']['winAmount']);
        $this->assertSame('2', $out[0]['c']['actions'][0]['data']['m']);
    }
}
