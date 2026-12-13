<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Keno Austria: its draws come every 180 s — tickets of players who left still settle
Schedule::command('keno:settle')->everyMinute()->withoutOverlapping();
