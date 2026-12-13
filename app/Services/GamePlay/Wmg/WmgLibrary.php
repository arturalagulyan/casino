<?php

namespace App\Services\GamePlay\Wmg;

use App\Models\WmgRound;
use App\Services\GamePlay\Kkm\RoundLibrary;

/** @extends RoundLibrary<WmgRound> */
class WmgLibrary extends RoundLibrary
{
    protected function model(): string
    {
        return WmgRound::class;
    }

    protected function prefix(): string
    {
        return 'wmg';
    }
}
