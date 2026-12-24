<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One whole round recorded from a Betboy demo session — the outcome library a
 * Push Gaming game's spins are served from (see the Push Gaming protocol). Mad
 * Cars' cars drive on from one paid spin to the next: there a "round" is the
 * chain of spins until the reels are clear again (one step each, `bet` their sum).
 *
 * @property int $id
 * @property string $game_key
 * @property string $mode
 * @property int $bet
 * @property int $win
 * @property bool $feature
 * @property list<array{cmd: string, req: string, reply: string}> $steps
 */
class PushGamingRound extends Model
{
    protected $table = 'pushgaming_rounds';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['steps' => 'array', 'feature' => 'boolean', 'bet' => 'integer', 'win' => 'integer'];
    }
}
