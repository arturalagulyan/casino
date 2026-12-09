<?php

namespace App\Services\GamePlay\Kkm;

use App\Models\KonamiOgsRound;

/** @extends RoundLibrary<KonamiOgsRound> */
class KonamiOgsLibrary extends RoundLibrary
{
    protected function model(): string
    {
        return KonamiOgsRound::class;
    }

    protected function prefix(): string
    {
        return 'konami-ogs';
    }
}
