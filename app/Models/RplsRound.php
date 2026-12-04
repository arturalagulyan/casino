<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One whole round recorded from an rpls demo session (Aristocrat's Pompeii, Wild Splash on wrapper2.html) — the outcome
 * library an rpls game's spins are served from: the round's `get`
 * reply (its free games in it).
 *
 * @property int $id
 * @property string $game_key
 * @property int $bet
 * @property int $win
 * @property bool $feature
 * @property list<array{cmd: string, req: string, reply: string}> $steps
 */
class RplsRound extends Model
{
    protected $table = 'rpls_rounds';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['steps' => 'array', 'feature' => 'boolean', 'bet' => 'integer', 'win' => 'integer'];
    }
}
