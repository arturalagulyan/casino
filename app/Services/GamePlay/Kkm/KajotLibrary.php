<?php

namespace App\Services\GamePlay\Kkm;

use App\Models\KajotRound;

/** @extends RoundLibrary<KajotRound> */
class KajotLibrary extends RoundLibrary
{
    protected function model(): string
    {
        return KajotRound::class;
    }

    protected function prefix(): string
    {
        return 'kajot';
    }
}
