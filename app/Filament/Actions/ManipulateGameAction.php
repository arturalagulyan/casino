<?php

namespace App\Filament\Actions;

use App\Enums\Currency;
use App\Enums\TxnDirection;
use App\Models\Game;
use App\Models\GameOwnBank;
use App\Services\Ledger;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;

/**
 * Per-game win/loss manipulation via the game's own bank (game_own_banks) —
 * {@see ManipulatePlayerAction} for a game. While active the game is a closed
 * loop: everyone's stakes feed this bank and their wins are paid from it. The
 * shop bank and players' own banks are not involved.
 */
class ManipulateGameAction
{
    public static function make(string $name = 'manipulateGame'): Action
    {
        return Action::make($name)
            ->label('Manipulate game')
            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->color('danger')
            ->visible(fn () => (bool) auth()->user()?->hasPermission('games.manipulate'))
            ->schema([
                Select::make('currency')
                    ->options(fn (Game $record) => self::currencies($record))
                    ->default(fn (Game $record) => $record->shop->currency->value)
                    ->helperText('Each currency has its own bank, used by players whose wallet is in that currency.')
                    ->live()
                    ->afterStateUpdated(function (?string $state, Game $record, Set $set) {
                        $bank = $state ? $record->ownBankFor($state) : null;
                        $set('is_active', (bool) $bank?->is_active);
                        $set('temp_rtp', $bank?->temp_rtp);
                    })
                    ->selectablePlaceholder(false)
                    ->required(),
                Toggle::make('is_active')
                    ->label('Manipulation active')
                    ->default(fn (Game $record) => (bool) $record->ownBankFor()?->is_active)
                    ->helperText('While on, all bets and wins in this game stay inside its own bank below — the shop game bank and players\' own banks are not used. Wins can never exceed what is in it; bets and top-ups refill it.'),
                TextInput::make('temp_rtp')
                    ->label('Individual RTP %')
                    ->numeric()->minValue(0)->maxValue(100)
                    ->default(fn (Game $record) => $record->ownBankFor()?->temp_rtp)
                    ->helperText('Optional. Overrides the shop / game RTP while manipulation is active. A player\'s individual RTP still comes first.'),
                Radio::make('direction')
                    ->options([
                        TxnDirection::Credit->value => 'Add to bank (fund wins)',
                        TxnDirection::Debit->value => 'Take from bank (suppress wins)',
                    ])
                    ->default(TxnDirection::Credit->value)
                    ->inline()
                    ->required(),
                TextInput::make('amount')
                    ->numeric()->minValue(0)
                    ->helperText(fn (Game $record, Get $get) => self::balanceSummary($record, $get('currency'))
                        .' Leave blank to only change the toggle / RTP.')
                    ->prefix(fn (Get $get) => $get('currency')),
            ])
            ->action(function (array $data, Game $record) {
                /** @var GameOwnBank $bank */
                $bank = $record->ownBanks()->firstOrCreate(['currency' => $data['currency']]);

                $bank->update([
                    'is_active' => (bool) ($data['is_active'] ?? false),
                    'temp_rtp' => filled($data['temp_rtp'] ?? null) ? (float) $data['temp_rtp'] : null,
                ]);

                if (filled($data['amount'] ?? null) && (float) $data['amount'] > 0) {
                    try {
                        app(Ledger::class)->adjustGameOwnBank(
                            $bank,
                            (float) $data['amount'],
                            TxnDirection::from($data['direction']),
                            auth()->user(),
                        );
                    } catch (\Throwable $e) {
                        Notification::make()->danger()->title('Bank not changed')->body($e->getMessage())->send();

                        return;
                    }
                }

                $record->unsetRelation('ownBanks');

                Notification::make()->success()
                    ->title($bank->is_active ? 'Manipulation active' : 'Manipulation off')
                    ->body(self::balanceSummary($record, $data['currency']))
                    ->send();
            });
    }

    /** @return array<string, string> every currency this game's shop holds a bank in */
    private static function currencies(Game $record): array
    {
        return collect([$record->shop->currency])
            ->concat($record->shop->banks()->get()->pluck('currency'))
            ->concat($record->ownBanks()->get()->pluck('currency'))
            ->mapWithKeys(fn (Currency $c) => [$c->value => $c->value])
            ->all();
    }

    private static function balanceSummary(Game $record, ?string $currency): string
    {
        $bank = $currency ? $record->ownBankFor($currency) : null;

        return $bank
            ? 'Bank balance: '.Money::format($bank->balance, $bank->currency).'.'
            : 'No bank for this game yet — saving will create one.';
    }
}
