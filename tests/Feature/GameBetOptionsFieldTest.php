<?php

namespace Tests\Feature;

use App\Filament\Resources\Games\Pages\EditGame;
use App\Filament\Resources\GameTemplates\Pages\EditGameTemplate;
use App\Models\Game;
use App\Models\GameTemplate;
use App\Models\Shop;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** The games form's bet ladder: one number box per bet, multiplied / divided in bulk. */
class GameBetOptionsFieldTest extends TestCase
{
    use RefreshDatabase;

    private Game $game;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $shop = Shop::create(['name' => 'S', 'slug' => 's', 'frontend' => 'default', 'currency' => 'EUR', 'rtp_percent' => 90]);
        $tpl = GameTemplate::create([
            'code' => 'T', 'title' => 'T', 'engine' => 'internal', 'device' => 'both', 'bank_type' => 'slots',
            'default_denomination' => 1, 'default_bet_options' => [1, 2, 5],
        ]);
        $this->game = Game::create([
            'shop_id' => $shop->id, 'template_id' => $tpl->id, 'bank_type' => 'slots', 'denomination' => 1,
            'bet_options' => [0.1, 0.25, 1, 50],
        ]);
        $admin = User::factory()->create(['shop_id' => $shop->id]);
        $admin->assignRole('admin');
        $this->actingAs($admin);
    }

    private function form(): Testable
    {
        return Livewire::test(EditGame::class, ['record' => $this->game->getKey()]);
    }

    private function bulk(Testable $form, string $action, float $by): Testable
    {
        return $form->callAction(TestAction::make($action)->schemaComponent('bet_options'), ['by' => $by]);
    }

    /** @param list<mixed> $bets */
    private function type(Testable $form, array $bets): Testable
    {
        return $form->set('data.bet_options', array_map(fn ($bet) => ['bet' => $bet], $bets));
    }

    private function saved(): ?array
    {
        return $this->game->fresh()->bet_options;
    }

    public function test_saving_untouched_keeps_the_ladder(): void
    {
        $this->form()->call('save')->assertHasNoFormErrors();

        $this->assertSame('[0.1, 0.25, 1, 50]', $this->game->fresh()->getRawOriginal('bet_options'));
    }

    public function test_multiply_and_divide_change_every_bet(): void
    {
        $form = $this->bulk($this->form(), 'multiplyBets', 3);
        $this->assertEquals([0.1, 0.25, 1, 50], $this->saved());   // nothing stored before save
        $form->call('save')->assertHasNoFormErrors();
        $this->assertEquals([0.3, 0.75, 3, 150], $this->saved());

        $this->bulk($this->form(), 'divideBets', 3)->call('save')->assertHasNoFormErrors();
        $this->assertEquals([0.1, 0.25, 1, 50], $this->saved());
    }

    public function test_dividing_too_far_is_refused_instead_of_losing_bets(): void
    {
        $this->bulk($this->form(), 'divideBets', 100)->assertNotified('Bets not changed')
            ->call('save');

        $this->assertEquals([0.1, 0.25, 1, 50], $this->saved());
    }

    public function test_typed_bets_are_sorted_without_blanks_or_repeats(): void
    {
        $this->type($this->form(), ['5', '0.5', null, '5', '20'])->call('save')->assertHasNoFormErrors();

        $this->assertEquals([0.5, 5, 20], $this->saved());
    }

    public function test_invalid_bets_are_rejected(): void
    {
        foreach (['-1', '0', '0.005', 'abc'] as $bad) {
            $this->type($this->form(), ['1', $bad])->call('save')->assertHasFormErrors();
        }

        $this->assertEquals([0.1, 0.25, 1, 50], $this->saved());
    }

    public function test_the_template_form_has_the_same_field(): void
    {
        $tpl = $this->game->template;
        $form = Livewire::test(EditGameTemplate::class, ['record' => $tpl->getKey()]);

        $form->call('save')->assertHasNoFormErrors();
        $this->assertSame('[1, 2, 5]', $tpl->fresh()->getRawOriginal('default_bet_options'));

        $form->callAction(TestAction::make('multiplyBets')->schemaComponent('default_bet_options'), ['by' => 1.5])
            ->call('save')->assertHasNoFormErrors();
        $this->assertEquals([1.5, 3, 7.5], $tpl->fresh()->default_bet_options);
        $this->assertEquals([0.1, 0.25, 1, 50], $this->saved());   // games keep their own
    }

    public function test_no_bets_inherits_the_template_and_its_bets_can_be_copied(): void
    {
        $this->type($this->form(), [])->call('save')->assertHasNoFormErrors();
        $this->assertNull($this->saved());

        $this->form()->callAction(TestAction::make('loadTemplateBets')->schemaComponent('bet_options'))->call('save');
        $this->assertEquals([1, 2, 5], $this->saved());
    }
}
