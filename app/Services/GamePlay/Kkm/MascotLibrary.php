<?php

namespace App\Services\GamePlay\Kkm;

use App\Models\MascotRound;

/** @extends RoundLibrary<MascotRound> */
class MascotLibrary extends RoundLibrary
{
    protected function model(): string
    {
        return MascotRound::class;
    }

    protected function prefix(): string
    {
        return 'mascot';
    }
}
