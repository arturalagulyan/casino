<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One whole round recorded from a NextGen demo session (Aristocrat games on NextGen's client) — the outcome
 * library a NextGen game's spins are served from: the round's BET
 * reply, then the rest of the round's (FEATURE_START / PICK / END, FREE_GAME).
 *
 * @property int $id
 * @property string $game_key
 * @property int $bet
 * @property int $win
 * @property bool $feature
 * @property list<array{cmd: string, req: string, reply: string}> $steps
 */
class NextgenRound extends Model
{
    protected $table = 'nextgen_rounds';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['steps' => 'array', 'feature' => 'boolean', 'bet' => 'integer', 'win' => 'integer'];
    }
}
