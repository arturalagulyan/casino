<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One whole round recorded from an Aristocrat demo session — the outcome
 * library an Aristocrat game's spins are served from: the paid gameSpin's
 * reply, then its free spins' (each its own gameSpin).
 *
 * @property int $id
 * @property string $game_key
 * @property int $bet
 * @property int $win
 * @property bool $feature
 * @property list<array{cmd: string, req: string, reply: string}> $steps
 */
class AristocratRound extends Model
{
    protected $table = 'aristocrat_rounds';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['steps' => 'array', 'feature' => 'boolean', 'bet' => 'integer', 'win' => 'integer'];
    }
}
