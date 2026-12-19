<?php

namespace App\Services\GamePlay\Relax;

use App\Models\RelaxRound;
use App\Services\GamePlay\Kkm\RoundLibrary;

/** @extends RoundLibrary<RelaxRound> */
class RelaxLibrary extends RoundLibrary
{
    protected function model(): string
    {
        return RelaxRound::class;
    }

    protected function prefix(): string
    {
        return 'relax';
    }
}
