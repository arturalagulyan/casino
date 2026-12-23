<?php

namespace App\Filament\Forms;

use App\Models\GameTemplate;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;

/**
 * A bet ladder (JSON list of numbers) edited as one number box per bet, with
 * "multiply / divide all". Saves a sorted list without blanks or repeats, or
 * null when empty (a game then inherits its template).
 *
 * Bets are whole cents: most game protocols round them to cents anyway.
 */
class BetOptionsField
{
    private const string BET = 'bet';

    public static function make(string $name, ?string $label = null): Repeater
    {
        return Repeater::make($name)
            ->label($label ?? str($name)->headline())
            ->simple(
                TextInput::make(self::BET)
                    ->numeric()
                    ->minValue(0.01)
                    ->step(0.01)
                    ->rule('decimal:0,2')
                    ->validationAttribute('bet')
                    ->extraInputAttributes(['style' => 'appearance:textfield;padding-inline:.5rem'])   // no spinner: room for the digits
            )
            ->defaultItems(0)
            ->reorderable(false)
            ->grid(['default' => 2, 'sm' => 3, 'md' => 5, 'lg' => 3, 'xl' => 4, '2xl' => 5])   // half-width section from lg up
            ->columnSpanFull()
            ->addActionLabel('Add bet')
            ->hintActions([
                self::scaleAction('multiplyBets', 'Multiply all', Heroicon::OutlinedXMark, fn (float $bet, float $by) => $bet * $by),
                self::scaleAction('divideBets', 'Divide all', Heroicon::OutlinedSlash, fn (float $bet, float $by) => $bet / $by),
                self::loadTemplateAction(),
            ])
            ->mutateDehydratedStateUsing(fn (Repeater $component, ?array $state) => self::ladder($component->dehydrateItems($state)) ?: null);
    }

    /** @param \Closure(float, float): float $scale */
    private static function scaleAction(string $name, string $label, Heroicon $icon, \Closure $scale): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->visible(fn (Repeater $component) => filled($component->getRawState()))
            ->modalWidth('sm')
            ->modalDescription('Changes every bet in the form. Nothing is stored until you save.')
            ->modalSubmitActionLabel('Apply')
            ->schema([
                TextInput::make('by')->label('By')->numeric()->minValue(0.0001)->required()->autofocus()->placeholder('e.g. 2'),
            ])
            ->action(function (array $data, Repeater $component, Action $action) use ($scale) {
                $items = $component->getRawState() ?? [];
                $before = $after = [];
                $rounded = false;

                foreach ($items as $key => $item) {
                    if (! is_numeric($item[self::BET] ?? null)) {
                        continue;
                    }
                    $exact = $scale((float) $item[self::BET], (float) $data['by']);
                    $before[] = (float) $item[self::BET];
                    $after[] = $items[$key][self::BET] = round($exact, 2);
                    $rounded = $rounded || abs($exact - round($exact, 2)) > 1e-9;
                }

                // rounding to cents may not lose a bet: none at 0, no two the same
                if (count(self::ladder($after)) < count(self::ladder($before))) {
                    Notification::make()->danger()->title('Bets not changed')
                        ->body('Some bets would become 0 or equal to another bet after rounding to 0.01.')->send();
                    $action->halt();
                }

                $component->rawState($items);

                if ($rounded) {
                    Notification::make()->warning()->title('Some bets were rounded to 0.01')->send();
                }
            });
    }

    /** Start from the template's ladder when this game has none of its own. */
    private static function loadTemplateAction(): Action
    {
        return Action::make('loadTemplateBets')
            ->label('Copy template bets')
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->visible(fn (Repeater $component, Get $get) => blank($component->getRawState()) && filled($get('template_id')))
            ->action(function (Repeater $component, Get $get) {
                $items = [];
                foreach (self::ladder(GameTemplate::find($get('template_id'))->default_bet_options ?? []) as $bet) {
                    $items[(string) $component->generateUuid()] = [self::BET => $bet];
                }

                if ($items === []) {
                    Notification::make()->warning()->title('The template has no bets of its own')->send();
                }

                $component->rawState($items);
            });
    }

    /**
     * @param  array<array-key, mixed>  $bets
     * @return list<float> ascending, positive, unique
     */
    private static function ladder(array $bets): array
    {
        $bets = array_filter(array_map('floatval', array_filter($bets, 'is_numeric')), fn (float $bet) => $bet > 0);
        $bets = array_values(array_unique($bets));
        sort($bets);

        return $bets;
    }
}
