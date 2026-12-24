<?php

namespace App\Services\GamePlay\Kkm;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

/**
 * Betboy demo sessions still open, on disk, by game: what a recorder left with
 * fun credits on it the next one plays on, rather than launching another —
 * Betboy limits launches (error 6038). A session lives half an hour from its
 * launch (its host answers 403 after that), however it is used.
 *
 * What is kept is what a live client starts from: the launch page or its URL.
 */
final class DemoSessions
{
    /** How long a session is played on after its launch, in seconds. */
    public const int LIFE = 28 * 60;

    private static function file(string $game): string
    {
        return storage_path("app/game-fetch/.sessions/{$game}.json");
    }

    /** @param int $at when it was launched */
    public static function put(string $game, string $launch, int $at): void
    {
        self::locked($game, fn (array $all) => [[...array_filter($all, fn (array $s) => $s['launch'] !== $launch), ['launch' => $launch, 'at' => $at]], null]);
    }

    public static function expired(int $at): bool
    {
        return time() - $at > self::LIFE;
    }

    /**
     * Take one out (put it back when done, if it still plays); null: none left.
     *
     * @return array{launch: string, at: int}|null
     */
    public static function take(string $game): ?array
    {
        return self::locked($game, function (array $all) {
            $one = array_shift($all);

            return [$all, $one];
        });
    }

    /**
     * @param  callable(list<array{launch: string, at: int}>): array{0: array<array{launch: string, at: int}>, 1: array{launch: string, at: int}|null}  $change
     * @return array{launch: string, at: int}|null
     */
    private static function locked(string $game, callable $change): ?array
    {
        return Cache::lock("demo-sessions:{$game}", 20)->block(20, function () use ($game, $change) {
            $file = self::file($game);
            $all = is_file($file) ? (array) json_decode((string) File::get($file), true) : [];
            [$all, $result] = $change(array_values(array_filter($all, fn ($s) => is_array($s) && ! self::expired((int) $s['at']))));
            File::ensureDirectoryExists(dirname($file));
            File::put($file, (string) json_encode(array_values($all), JSON_UNESCAPED_SLASHES));

            return $result;
        });
    }
}
