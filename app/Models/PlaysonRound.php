<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One whole round recorded from a Playson demo session — the outcome library
 * a Playson game's spins are served from: the paid spin's `bet` reply, then
 * one per free spin / respin / Hold-and-Win round / choice it led to.
 *
 * @property int $id
 * @property string $game_key
 * @property int $bet_cents
 * @property int $win_cents
 * @property bool $feature
 * @property int|null $choice
 * @property int $start_credit
 * @property list<array{cmd: string, req: string, reply: string}> $steps
 */
class PlaysonRound extends Model
{
    protected $table = 'playson_rounds';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['steps' => 'array', 'feature' => 'boolean', 'bet_cents' => 'integer', 'win_cents' => 'integer',
            'start_credit' => 'integer', 'choice' => 'integer'];
    }
}
