<?php

namespace App\Services\GamePlay\Betsoft;

use App\Models\BetsoftRound;
use App\Services\GamePlay\Kkm\RoundLibrary;

/** @extends RoundLibrary<BetsoftRound> */
class BetsoftLibrary extends RoundLibrary
{
    protected function model(): string
    {
        return BetsoftRound::class;
    }

    protected function prefix(): string
    {
        return 'betsoft';
    }
}
