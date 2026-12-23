<?php

namespace App\Models;

use App\Enums\Currency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One game's own bank (per-game manipulation) — see the migration. Not to
 * be confused with {@see GameBank}, the pool shared by all of a shop's games.
 *
 * @property int $id
 * @property int $game_id
 * @property Currency $currency
 * @property numeric $balance
 * @property numeric|null $temp_rtp
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Game $game
 *
 * @mixin \Eloquent
 */
class GameOwnBank extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'currency' => Currency::class,
            'balance' => 'decimal:4',
            'temp_rtp' => 'decimal:4',
            'is_active' => 'boolean',
        ];
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }
}
