<?php

namespace Tests\Feature;

use App\Enums\TxnDirection;
use App\Filament\Resources\Games\Pages\ListGames;
use App\Filament\Resources\Games\Pages\ViewGame;
use App\Models\Game;
use App\Models\GameBank;
use App\Models\GameOwnBank;
use App\Models\GameTemplate;
use App\Models\Shop;
use App\Models\User;
use App\Models\UserBank;
use App\Services\Banker;
use App\Services\GamePlay\GameContext;
use App\Services\Ledger;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Per-game win/loss manipulation via game_own_banks (PlayerManipulationTest, for a game). */
class GameManipulationTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;

    private Game $game;

    private User $player;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->shop = Shop::create([
            'name' => 'Manip', 'slug' => 'manip', 'frontend' => 'default',
            'currency' => 'EUR', 'rtp_percent' => 90, 'player_limit' => 1_000_000, 'max_win_multiplier' => 500,
        ]);
        GameBank::create(['shop_id' => $this->shop->id, 'currency' => 'EUR', 'slots' => 50_000]);
        $this->game = $this->makeGame('One');
        $this->player = $this->makeUser('user');
        $this->player->wallet->update(['balance' => 10_000]);
    }

    private function makeGame(string $code): Game
    {
        $tpl = GameTemplate::create([
            'code' => $code, 'title' => $code, 'engine' => 'internal', 'device' => 'both',
            'bank_type' => 'slots', 'default_denomination' => 1,
        ]);

        return Game::create([
            'shop_id' => $this->shop->id, 'template_id' => $tpl->id, 'bank_type' => 'slots',
            'denomination' => 1, 'is_visible' => true, 'bet_options' => [10],
        ]);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create(['shop_id' => $this->shop->id, 'currency' => 'EUR']);
        $user->assignRole($role);

        return $user;
    }

    /** @param array<string, mixed> $attributes */
    private function ownBank(array $attributes = []): GameOwnBank
    {
        return $this->game->ownBanks()->create($attributes + ['currency' => 'EUR', 'balance' => 500, 'is_active' => true]);
    }

    private function context(?Game $game = null): GameContext
    {
        return new GameContext($this->player, $game ?? $this->game, app(Ledger::class), app(Banker::class));
    }

    private function shopPool(): float
    {
        return (float) $this->shop->bank('EUR')->slots;
    }

    public function test_stakes_and_wins_both_stay_inside_the_games_own_bank(): void
    {
        $bank = $this->ownBank();
        $ctx = $this->context();

        $ctx->placeBet(100);
        $this->assertSame(590.0, (float) $bank->fresh()->balance);   // + 90% of the stake
        $this->assertSame(590.0, $ctx->bankAvailable());

        $this->assertSame(200.0, $ctx->awardWin(200));
        $this->assertSame(390.0, (float) $bank->fresh()->balance);
        $this->assertSame(390.0, $ctx->bankAvailable());

        // a gamble loss goes back where the win came from
        $ctx->clawback(50);
        $this->assertSame(440.0, (float) $bank->fresh()->balance);

        // wins are capped by the bank, never dipping into the shop's
        $this->assertSame(440.0, $ctx->awardWin(9_999));
        $this->assertSame(0.0, $ctx->awardWin(10));
        $this->assertSame(50_000.0, $this->shopPool());
    }

    public function test_players_of_one_game_share_its_bank(): void
    {
        $bank = $this->ownBank(['balance' => 10]);
        $this->context()->placeBet(100);

        $this->player = $this->makeUser('user');
        $this->assertSame(100.0, $this->context()->bankAvailable());
        $this->assertSame(100.0, $this->context()->awardWin(500));
        $this->assertSame(0.0, (float) $bank->fresh()->balance);
    }

    public function test_other_games_and_inactive_or_other_currency_banks_use_the_shop_bank(): void
    {
        $bank = $this->ownBank();
        $this->assertSame(50_000.0, $this->context($this->makeGame('Two'))->bankAvailable());

        $bank->update(['is_active' => false]);
        $this->assertSame(50_000.0, $this->context()->bankAvailable());

        $bank->update(['is_active' => true, 'currency' => 'USD']);
        $this->assertSame(50_000.0, $this->context()->bankAvailable());
    }

    public function test_negative_bank_freezes_wins(): void
    {
        $this->ownBank(['balance' => -100]);

        $this->assertSame(0.0, $this->context()->bankAvailable());
        $this->assertSame(0.0, $this->context()->awardWin(10));
    }

    public function test_the_games_bank_is_used_even_by_players_with_their_own_active_bank(): void
    {
        $gameBank = $this->ownBank(['temp_rtp' => 40]);
        $this->assertSame(40.0, $this->context()->rtpTarget());

        $userBank = UserBank::create([
            'user_id' => $this->player->id, 'shop_id' => $this->shop->id, 'currency' => 'EUR',
            'slots' => 70, 'is_active' => true, 'temp_rtp' => 25,
        ]);

        $ctx = $this->context();
        $this->assertSame(25.0, $ctx->rtpTarget());
        $ctx->placeBet(100);   // individual RTP still applies: 25 to the bank
        $ctx->awardWin(20);
        $this->assertSame(70.0, (float) $userBank->fresh()->slots);
        $this->assertSame(505.0, (float) $gameBank->fresh()->balance);
        $this->assertSame(50_000.0, $this->shopPool());
    }

    public function test_inactive_bank_rtp_is_ignored(): void
    {
        $this->ownBank(['temp_rtp' => 40, 'is_active' => false]);

        $this->assertSame(90.0, $this->context()->rtpTarget());
    }

    public function test_adjusting_the_bank_writes_one_audited_transaction(): void
    {
        $bank = $this->ownBank(['balance' => 100]);
        $admin = $this->makeUser('admin');

        $txn = app(Ledger::class)->adjustGameOwnBank($bank, 150, TxnDirection::Debit, $admin);

        $this->assertSame(-50.0, (float) $bank->fresh()->balance);
        $this->assertSame('game_own_bank', $txn->source->value);
        $this->assertSame(100.0, (float) $txn->balance_before);
        $this->assertSame($admin->id, $txn->counterparty_id);
        $this->assertSame($this->game->id, $txn->context['game']);
        $this->assertDatabaseCount('transactions', 1);
    }

    public function test_admin_sets_a_game_bank_from_the_panel(): void
    {
        $this->actingAs($this->makeUser('admin'));

        Livewire::test(ViewGame::class, ['record' => $this->game->getKey()])
            ->callAction('manipulateGame', [
                'currency' => 'EUR', 'is_active' => true, 'temp_rtp' => 55, 'direction' => 'credit', 'amount' => 250,
            ])
            ->assertHasNoActionErrors()
            ->assertSee('Own bank / manipulation');

        $bank = $this->game->ownBankFor('EUR');
        $this->assertTrue($bank->is_active);
        $this->assertSame(55.0, (float) $bank->temp_rtp);
        $this->assertSame(250.0, (float) $bank->balance);

        $other = $this->makeGame('Two');
        Livewire::test(ListGames::class)
            ->filterTable('manipulation_active', true)
            ->assertCanSeeTableRecords([$this->game])
            ->assertCanNotSeeTableRecords([$other]);
    }

    public function test_switching_currency_loads_that_banks_settings(): void
    {
        GameBank::create(['shop_id' => $this->shop->id, 'currency' => 'USD']);
        $this->ownBank(['currency' => 'USD', 'temp_rtp' => 30]);
        $this->actingAs($this->makeUser('admin'));

        Livewire::test(ViewGame::class, ['record' => $this->game->getKey()])
            ->mountAction('manipulateGame')
            ->assertActionDataSet(['currency' => 'EUR', 'is_active' => false])
            ->set('mountedActions.0.data.currency', 'USD')
            ->assertActionDataSet(['is_active' => true, 'temp_rtp' => 30]);
    }

    public function test_manager_may_not_manipulate_games(): void
    {
        $this->actingAs($this->makeUser('manager'));

        Livewire::test(ListGames::class)->assertTableActionHidden('manipulateGame', $this->game);
    }
}
