<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One whole round recorded from a Betboy demo session — the outcome library a
 * Betsoft game's spins are served from (see the Betsoft protocol). A step is one
 * command and its reply: the spin, then the bonus steps it goes on with; `cmd` is
 * `spin`, `next`, `pick:<choice>` or `fs:<free spins>`. A reply's BALANCE is what
 * the round has won so far, in coins.
 *
 * @property int $id
 * @property string $game_key
 * @property string $mode
 * @property int $bet
 * @property int $win
 * @property bool $feature
 * @property list<array{cmd: string, req: string, reply: string}> $steps
 */
class BetsoftRound extends Model
{
    protected $table = 'betsoft_rounds';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['steps' => 'array', 'feature' => 'boolean', 'bet' => 'integer', 'win' => 'integer'];
    }
}
