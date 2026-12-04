<?php

namespace Tests\Feature;

use App\Enums\ClientProtocol;
use App\Models\Game;
use App\Models\GameBank;
use App\Models\GameSession;
use App\Models\GameTemplate;
use App\Models\NextgenRound;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * NextGen rounds are recorded at 1 a line and served × the bet a line; the whole
 * win is paid at the BET, the round's other messages replay its steps (the
 * balance as the recording's went), a pick's reply naming the player's pick.
 */
class NextgenProtocolTest extends TestCase
{
    use RefreshDatabase;

    private const string INIT = '&MSGID=INIT&B=10000&LIM=1|12500|&BD=1|2|5|&BDD=1&BPL=1&LB=25&RSTM=1;0|&UGB=1';

    /** @return array{0: Game, 1: User, 2: GameSession} */
    private function nextgenGame(): array
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $shop = Shop::create(['name' => 'A', 'slug' => 'a', 'frontend' => 'default', 'currency' => 'EUR',
            'rtp_percent' => 96, 'max_win_multiplier' => 5000, 'player_limit' => 100000]);
        GameBank::create(['shop_id' => $shop->id, 'currency' => 'EUR', 'slots' => 100000]);
        $tpl = GameTemplate::create([
            'code' => 'TestNextgen', 'title' => 'Test NextGen', 'engine' => 'internal', 'device' => 'both', 'bank_type' => 'slots',
            'client_protocol' => ClientProtocol::Nextgen, 'default_denomination' => 1,
            'bonus_config' => ['nextgen' => ['game_key' => 'tg', 'name' => 'Test', 'game' => 'tg', 'cost' => 25, 'init' => self::INIT, 'reelstrip' => '&MSGID=REELSTRIP&B=10000&RC=5']],
        ]);
        $game = Game::create(['shop_id' => $shop->id, 'template_id' => $tpl->id, 'bank_type' => 'slots', 'denomination' => 1,
            'is_visible' => true, 'bet_options' => [0.25, 0.5, 1.25], 'rtp_percent' => 96, 'max_win_multiplier' => 5000]);
        $player = User::factory()->create(['shop_id' => $shop->id, 'currency' => 'EUR']);
        $player->assignRole('user');
        $player->wallet->update(['balance' => 100]);
        $session = GameSession::create(['user_id' => $player->id, 'game_id' => $game->id, 'token' => 'ng'.uniqid(), 'is_active' => true]);

        return [$game, $player, $session];
    }

    private function send(GameSession $s, string $payload): string
    {
        $xml = '<gdmRequest><token>x</token><methodName>processGameMessage</methodName><payload>'.htmlspecialchars("GN=tg&PID=999x&{$payload}").'</payload></gdmRequest>';
        $r = $this->call('POST', "/nextgen/{$s->token}/spin", [], [], [], ['CONTENT_TYPE' => 'text/xml'], $xml)->assertOk();
        preg_match('#CDATA\[(.*?)\]\]#s', (string) $r->getContent(), $m);

        return $m[1] ?? '';
    }

    /** A feature round at 1 a line: BET 0 (B 9975), pick revealing 150 (credited), END. */
    private function round(): NextgenRound
    {
        return NextgenRound::create(['game_key' => 'tg', 'bet' => 25, 'win' => 150, 'feature' => true, 'created_at' => now(), 'steps' => [
            ['cmd' => 'BET', 'req' => 'MSGID=BET&BPL=1&LB=25&', 'reply' => '&MSGID=BET&B=9975&RID=2&NRID=0&BPL=1&LB=25&RS=1|2|3|4|5|&TW=0&FID=3|&CFG=3&FS_3=0&NFR_3=1'],
            ['cmd' => 'FEATURE_START', 'req' => 'MSGID=FEATURE_START&CFG=3&', 'reply' => '&MSGID=FEATURE_START&B=9975&TW=0&AB=9975'],
            ['cmd' => 'FEATURE_PICK', 'req' => 'MSGID=FEATURE_PICK&CFG=3&FP=1|1|1|', 'reply' => '&MSGID=FEATURE_PICK&B=10125&CFG=3&FS_3=1&NFR_3=1&FPM_3=1;|&CFR_3=1&TW=150'],
            ['cmd' => 'FEATURE_END', 'req' => 'MSGID=FEATURE_END&CFG=3&', 'reply' => '&MSGID=FEATURE_END&B=10125&RID=2&NRID=0&TW=150'],
        ]]);
    }

    public function test_init_carries_our_balance(): void
    {
        [, , $s] = $this->nextgenGame();
        $this->assertStringContainsString('&B=10000&', $this->send($s, 'MSGID=INIT&MSGINDEX=1&'));
        $this->assertStringStartsWith('&MSGID=REELSTRIP', $this->send($s, 'MSGID=REELSTRIP&MSGINDEX=2&'));
    }

    public function test_a_feature_round_is_paid_at_the_bet_scaled_and_the_pick_is_the_players(): void
    {
        [, $player, $s] = $this->nextgenGame();
        Cache::put('nextgen:force:tg', $this->round()->id, 60);
        $this->send($s, 'MSGID=INIT&MSGINDEX=1&');

        // 2 a line: stake 0.50, the round's 150 × 2 = 3.00 paid at once
        $bet = $this->send($s, 'MSGID=BET&BPL=2&LB=25&');
        $this->assertStringStartsWith('&MSGID=BET&', $bet);
        $this->assertStringContainsString('&B=9950&', $bet);                  // the feature's win not credited yet
        $this->assertStringContainsString('&BPL=2&', $bet);
        $this->assertEqualsWithDelta(100 - 0.50 + 3.00, (float) $player->wallet->fresh()->balance, 0.001);
        $this->send($s, 'MSGID=FEATURE_START&CFG=3&');
        $pick = $this->send($s, 'MSGID=FEATURE_PICK&CFG=3&FP=1|1|7|');
        $this->assertStringContainsString('&FPM_3=7;|', $pick);                // the player's pick
        $this->assertStringEndsWith('&TW=300', $pick);
        $this->assertStringContainsString('&B=10250&', $pick);
        $this->assertStringContainsString('&B=10250&', $this->send($s, 'MSGID=FEATURE_END&CFG=3&'));
        $this->assertEqualsWithDelta(100 - 0.50 + 3.00, (float) $player->wallet->fresh()->balance, 0.001);
    }

    public function test_a_bet_off_the_menu_or_over_the_balance_is_refused(): void
    {
        [, $player, $s] = $this->nextgenGame();
        $this->round();
        $this->send($s, 'MSGID=INIT&MSGINDEX=1&');
        $this->assertStringContainsString('MSGID=ERROR', $this->send($s, 'MSGID=BET&BPL=3&LB=25&'));
        $this->assertStringContainsString('MSGID=ERROR', $this->send($s, 'MSGID=BET&BPL=1&LB=20&'));
        $player->wallet->update(['balance' => 0.10]);
        $this->assertStringContainsString('MSGID=ERROR', $this->send($s, 'MSGID=BET&BPL=1&LB=25&'));
        $this->assertEqualsWithDelta(0.10, (float) $player->wallet->fresh()->balance, 0.001);
    }
}
