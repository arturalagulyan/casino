<?php

namespace App\Services\GamePlay\Nolimit;

use App\Models\NolimitRound;
use App\Services\GamePlay\Kkm\RoundLibrary;

/** @extends RoundLibrary<NolimitRound> */
class NolimitLibrary extends RoundLibrary
{
    protected bool $mixesBuys = true;

    protected function model(): string
    {
        return NolimitRound::class;
    }

    protected function prefix(): string
    {
        return 'nolimit';
    }
}
