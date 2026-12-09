<?php

namespace App\Services\GamePlay\Kkm;

use App\Models\KonamiRound;

/** @extends RoundLibrary<KonamiRound> */
class KonamiLibrary extends RoundLibrary
{
    protected function model(): string
    {
        return KonamiRound::class;
    }

    protected function prefix(): string
    {
        return 'konami';
    }
}
