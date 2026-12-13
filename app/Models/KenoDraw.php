<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A Keno Austria draw: 20 numbers of 1–80, in the order drawn; `round` is its
 * draw time ÷ 180 s (see KenoServer).
 *
 * @property int $round
 * @property list<int> $numbers
 * @property Carbon $drawn_at
 */
class KenoDraw extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'round';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['round' => 'integer', 'numbers' => 'array', 'drawn_at' => 'datetime'];
    }
}
