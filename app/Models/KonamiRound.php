<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One whole round recorded from a Betboy demo session — the outcome library a
 * Konami game's spins are served from (see the Konami protocol).
 *
 * @property int $id
 * @property string $game_key
 * @property string $mode
 * @property int $bet
 * @property int $win
 * @property bool $feature
 * @property list<array{cmd: string, req: string, reply: string}> $steps
 */
class KonamiRound extends Model
{
    protected $table = 'konami_rounds';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['steps' => 'array', 'feature' => 'boolean', 'bet' => 'integer', 'win' => 'integer'];
    }
}
