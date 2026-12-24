<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One whole round recorded from a Betboy demo session — the outcome library a
 * Nolimit City game's spins are served from (see the Nolimit protocol). A step
 * is one bet and its reply: the spin (or bought feature), then the free bets it
 * goes on with; `cmd` is `spin`, `next` or `pick:<option>`.
 *
 * @property int $id
 * @property string $game_key
 * @property string $mode
 * @property int $bet
 * @property int $win
 * @property bool $feature
 * @property list<array{cmd: string, req: string, reply: string}> $steps
 */
class NolimitRound extends Model
{
    protected $table = 'nolimit_rounds';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['steps' => 'array', 'feature' => 'boolean', 'bet' => 'integer', 'win' => 'integer'];
    }
}
