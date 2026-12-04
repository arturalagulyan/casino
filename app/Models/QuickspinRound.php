<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One whole round recorded from a Quickspin demo session — the outcome
 * library a Quickspin game's spins are served from: the round's first `play`
 * reply, then the rest of the round's (free spins, picks: each its own `play`).
 *
 * @property int $id
 * @property string $game_key
 * @property int $bet
 * @property int $win
 * @property bool $feature
 * @property list<array{cmd: string, req: string, reply: string}> $steps
 */
class QuickspinRound extends Model
{
    protected $table = 'quickspin_rounds';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['steps' => 'array', 'feature' => 'boolean', 'bet' => 'integer', 'win' => 'integer'];
    }
}
