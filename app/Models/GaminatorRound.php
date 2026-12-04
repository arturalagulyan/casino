<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One whole round recorded from a Gaminator demo session — the outcome
 * library a Gaminator game's spins are served from: the paid spin's
 * reply, then the free games' (each its own `spin` request).
 *
 * @property int $id
 * @property string $game_key
 * @property int $bet
 * @property int $win
 * @property bool $feature
 * @property list<array{cmd: string, req: string, reply: string}> $steps
 */
class GaminatorRound extends Model
{
    protected $table = 'gaminator_rounds';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['steps' => 'array', 'feature' => 'boolean', 'bet' => 'integer', 'win' => 'integer'];
    }
}
