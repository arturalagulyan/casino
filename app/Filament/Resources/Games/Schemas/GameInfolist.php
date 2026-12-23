<?php

namespace App\Filament\Resources\Games\Schemas;

use App\Models\Game;
use App\Models\GameOwnBank;
use App\Support\Money;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class GameInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                ImageEntry::make('template.poster_path')
                    ->label('Poster')
                    ->disk('public')
                    ->height(120)
                    ->placeholder('no poster'),
                TextEntry::make('shop.name')
                    ->label('Shop'),
                TextEntry::make('template.title')
                    ->label('Template'),
                TextEntry::make('jackpot.name')
                    ->label('Jackpot')
                    ->placeholder('-'),
                TextEntry::make('title')
                    ->placeholder('-'),
                TextEntry::make('label')
                    ->badge()
                    ->placeholder('-'),
                TextEntry::make('bank_type')
                    ->badge(),
                TextEntry::make('reserve_percent')
                    ->numeric(),
                TextEntry::make('cask')
                    ->numeric(),
                TextEntry::make('denomination')
                    ->numeric(),
                TextEntry::make('scale_mode')
                    ->badge(),
                TextEntry::make('view_state')
                    ->badge(),
                IconEntry::make('is_visible')
                    ->boolean(),
                TextEntry::make('sort_order')
                    ->numeric(),
                TextEntry::make('total_bet')
                    ->numeric(),
                TextEntry::make('total_win')
                    ->numeric(),
                TextEntry::make('rounds_count')
                    ->numeric(),
                TextEntry::make('created_at')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('updated_at')
                    ->dateTime()
                    ->placeholder('-'),

                Section::make('Own bank / manipulation')
                    ->description('While active, all bets and wins in this game stay inside its own bank below instead of the shop game bank. Use the "Manipulate game" action to change it.')
                    ->columnSpanFull()
                    ->visible(fn (Game $record) => $record->ownBanks->isNotEmpty())
                    ->schema([
                        RepeatableEntry::make('ownBanks')
                            ->hiddenLabel()
                            ->columns(4)
                            ->schema([
                                TextEntry::make('currency')->badge(),
                                IconEntry::make('is_active')->label('Active')->boolean(),
                                TextEntry::make('temp_rtp')
                                    ->label('Individual RTP %')
                                    ->placeholder('shop / game default'),
                                TextEntry::make('balance')
                                    ->formatStateUsing(fn ($state, GameOwnBank $record) => Money::format($state, $record->currency)),
                            ]),
                    ]),
            ]);
    }
}
