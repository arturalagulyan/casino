<?php

namespace App\Services\GamePlay\Kkm;

use App\Services\GamePlay\ReturnSteering;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Picks the recorded round a spin is served from, for the Kajot / Konami /
 * Mascot outcome libraries (one table each, the same shape: game_key, mode,
 * bet, win, feature, steps).
 *
 * The library's own return is the provider's (rounds drawn uniformly reproduce
 * its distribution). Our controls sit on top: {@see ReturnSteering} steers it
 * to the shop's target both ways, and a draw paying more than the bank (or the
 * max-win cap) can cover is then swapped for one that fits.
 *
 * Testing aid: a round forced for a game — tinker:
 * Cache::put("<prefix>:force:<game>", <id>, 300).
 *
 * @template T of Model
 */
abstract class RoundLibrary
{
    /** @return class-string<T> */
    abstract protected function model(): string;

    /** Cache key prefix, e.g. "kajot". */
    abstract protected function prefix(): string;

    /** @return array{rounds: int, rtp: float, rare_rtp: float, hit: float, max_win: int, features: int} */
    public function stats(string $game, string $mode = ''): array
    {
        return Cache::remember("{$this->prefix()}:library:{$game}:{$mode}", 600, function () use ($game, $mode) {
            $q = $this->query($game, $mode);
            $staked = (float) (clone $q)->sum('bet');

            return [
                'rounds' => (clone $q)->count(),
                'rtp' => $staked > 0 ? 100 * (float) (clone $q)->sum('win') / $staked : 0.0,
                'max_win' => (int) (clone $q)->max('win'),
                'features' => (clone $q)->where('feature', true)->count(),
            ] + ReturnSteering::stats(clone $q, 'win', 'bet');
        });
    }

    public function forget(string $game, string $mode = ''): void
    {
        Cache::forget("{$this->prefix()}:library:{$game}:{$mode}");
    }

    /**
     * A round for one spin — see the class doc. `$maxWin` is in the library's
     * recorded units (the cap at the stake it was recorded at).
     *
     * @return T
     */
    public function pick(string $game, float $rtpTarget, int $maxWin, string $mode = ''): Model
    {
        $stats = $this->stats($game, $mode);
        if ($stats['rounds'] === 0) {
            throw new RuntimeException("No recorded rounds for {$this->prefix()} game '{$game}'".($mode !== '' ? " ({$mode})" : '').' — run '.$this->prefix().':sample first');
        }
        if ($forced = Cache::pull("{$this->prefix()}:force:{$game}")) {
            return $this->model()::query()->findOrFail($forced);
        }
        $round = $this->random($game, $mode);
        $round = match (ReturnSteering::decide($stats, $rtpTarget, $round->win, $round->bet)) {
            ReturnSteering::LOSE => $this->random($game, $mode, 0) ?? $round,
            ReturnSteering::WIN => $this->random($game, $mode, null, true) ?? $round,
            default => $round,
        };
        if ($round->win > $maxWin) {
            $round = $this->random($game, $mode, $maxWin) ?? $this->random($game, $mode, 0) ?? $round;
        }

        return $round;
    }

    /** @return \Illuminate\Database\Eloquent\Builder<T> */
    private function query(string $game, string $mode)
    {
        return $this->model()::query()->where('game_key', $game)->where('mode', $mode);
    }

    /** @return T|null */
    private function random(string $game, string $mode, ?int $maxWin = null, bool $winning = false): ?Model
    {
        $q = $this->query($game, $mode);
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

        return $this->model()::query()->find($id);
    }
}
