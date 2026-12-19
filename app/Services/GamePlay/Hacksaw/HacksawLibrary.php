<?php

namespace App\Services\GamePlay\Hacksaw;

use App\Models\HacksawRound;
use App\Services\GamePlay\Kkm\RoundLibrary;

/** @extends RoundLibrary<HacksawRound> */
class HacksawLibrary extends RoundLibrary
{
    protected function model(): string
    {
        return HacksawRound::class;
    }

    protected function prefix(): string
    {
        return 'hacksaw';
    }
}
