<?php

namespace App\Console\Commands\Keno;

use App\Services\GamePlay\Keno\KenoServer;
use Illuminate\Console\Command;

/**
 * Make Keno Austria's due draws and pay the tickets on them — scheduled every
 * minute, so tickets settle when their players have left (a player in the game
 * settles them on their own polls first).
 */
class SettleKenoCommand extends Command
{
    protected $signature = 'keno:settle';

    protected $description = 'Draw Keno Austria\'s due rounds and settle their tickets';

    public function handle(KenoServer $server): int
    {
        $n = $server->settleDue();
        if ($n > 0) {
            $this->info("{$n} ticket(s) settled");
        }

        return self::SUCCESS;
    }
}
