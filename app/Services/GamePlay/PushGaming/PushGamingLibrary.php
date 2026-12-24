<?php

namespace App\Services\GamePlay\PushGaming;

use App\Models\PushGamingRound;
use App\Services\GamePlay\Kkm\RoundLibrary;
use App\Services\GamePlay\ReturnSteering;
use Illuminate\Support\Facades\Cache;

/** @extends RoundLibrary<PushGamingRound> */
class PushGamingLibrary extends RoundLibrary
{
    protected bool $mixesBuys = true;

    protected function model(): string
    {
        return PushGamingRound::class;
    }

    protected function prefix(): string
    {
        return 'pushgaming';
    }

    /**
     * Mad Cars' cars stay for the next spin, so a run of linked spins is one
     * round here, its stake all of theirs. ReturnSteering takes every round to
     * cost the same, and swapping in a winning run also adds its stake: its
     * `hit` is set so that the odds it derives make up for that.
     */
    public function stats(string $game, string $mode = ''): array
    {
        $stats = parent::stats($game, $mode);
        if ($game !== 'madcars_pg' || $mode !== '' || $stats['rounds'] === 0) {
            return $stats;
        }
        $stats['hit'] = Cache::remember("pushgaming:runs:{$game}:{$stats['rounds']}:".round($stats['rtp'], 4), 600, function () use ($game, $stats): float {
            $all = PushGamingRound::query()->where('game_key', $game)->where('mode', '');
            $wins = ReturnSteering::ordinaryWins(clone $all, 'win', 'bet');
            $lost = (clone $all)->where('win', '<=', 0);
            $more = (float) (clone $wins)->avg('bet') - (float) (clone $lost)->avg('bet');
            // (what a swap adds, at a target of 90 %: the usual ones differ little)
            $gain = (float) $wins->avg('win') - 0.9 * $more;
            if ($more <= 0 || $gain <= 0) {
                return $stats['hit'];
            }
            $odds = $stats['rtp'] / 100 * (float) $all->sum('bet') / ($lost->count() * $gain);

            return $odds / (1 + $odds);
        });

        return $stats;
    }
}
