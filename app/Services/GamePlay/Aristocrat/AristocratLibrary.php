<?php

namespace App\Services\GamePlay\Aristocrat;

use App\Models\AristocratRound;
use App\Services\GamePlay\ReturnSteering;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Picks the recorded Aristocrat round a spin is served from.
 *
 * The library's own return is Aristocrat's (rounds drawn uniformly reproduce its
 * distribution). Our controls sit on top: {@see ReturnSteering} steers
 * it to the shop's target both ways, and a draw paying more than the bank (or
 * the max-win cap) can cover is then swapped for one that fits.
 */
class AristocratLibrary
{
    /** @return array{rounds: int, rtp: float, rare_rtp: float, hit: float, max_win: int, features: int} */
    public function stats(string $game): array
    {
        return Cache::remember("aristocrat:library:{$game}", 600, function () use ($game) {
            $q = AristocratRound::query()->where('game_key', $game);
            $staked = (float) (clone $q)->sum('bet');

            return [
                'rounds' => (clone $q)->count(),
                'rtp' => $staked > 0 ? 100 * (float) (clone $q)->sum('win') / $staked : 0.0,
                'max_win' => (int) (clone $q)->max('win'),
                'features' => (clone $q)->where('feature', true)->count(),
            ] + ReturnSteering::stats(clone $q, 'win', 'bet');
        });
    }

    public function forget(string $game): void
    {
        Cache::forget("aristocrat:library:{$game}");
    }

    /** A round for one spin — see the class doc. `$maxWin` is in recorded cents (1 cent a line). */
    public function pick(string $game, float $rtpTarget, int $maxWin): AristocratRound
    {
        $stats = $this->stats($game);
        if ($stats['rounds'] === 0) {
            throw new RuntimeException("No recorded rounds for Aristocrat game '{$game}' — run aristocrat:sample first");
        }
        // testing aid: a round forced for this game (tinker: Cache::put("aristocrat:force:<game>", <id>, 300))
        if ($forced = Cache::pull("aristocrat:force:{$game}")) {
            return AristocratRound::query()->findOrFail($forced);
        }
        $round = $this->random($game);
        $round = match (ReturnSteering::decide($stats, $rtpTarget, $round->win, $round->bet)) {
            ReturnSteering::LOSE => $this->random($game, 0) ?? $round,
            ReturnSteering::WIN => $this->random($game, null, true) ?? $round,
            default => $round,
        };
        if ($round->win > $maxWin) {
            $round = $this->random($game, $maxWin) ?? $this->random($game, 0) ?? $round;
        }

        return $round;
    }


    private function random(string $game, ?int $maxWin = null, bool $winning = false): ?AristocratRound
    {
        $q = AristocratRound::query()->where('game_key', $game);
        if ($maxWin !== null) {
            $q->where('win', '<=', $maxWin);
        }
        if ($winning) {
            ReturnSteering::ordinaryWins($q, 'win', 'bet');
        }
        $n = (clone $q)->count();

        if ($n === 0) {
            return null;
        }
        // the id alone: sorting whole rows (their JSON steps) runs MySQL out of sort memory
        $id = $q->orderBy('id')->offset(random_int(0, $n - 1))->value('id');

        return AristocratRound::query()->find($id);
    }
}
