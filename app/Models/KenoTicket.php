<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A Keno Austria ticket: 1–10 numbers on one draw. Its stake is taken when it is
 * placed; hits and payout are known once the draw is, the payout credited at
 * settlement (status WON / LOST).
 *
 * @property int $id
 * @property int $user_id
 * @property int $game_id
 * @property int $shop_id
 * @property int $round
 * @property list<int> $numbers
 * @property string $stake
 * @property int|null $hits
 * @property string|null $payout
 * @property string $status
 * @property Carbon|null $settled_at
 * @property Carbon $created_at
 */
class KenoTicket extends Model
{
    public const string OPEN = 'OPEN';

    public const string WON = 'WON';

    public const string LOST = 'LOST';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['round' => 'integer', 'numbers' => 'array', 'hits' => 'integer', 'settled_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }
}
