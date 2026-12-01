<?php

namespace App\Services\GamePlay\Crash;

/** One stake on one crash round (a "ticket"). */
final class CrashBet
{
    /** placed, its round not flying yet — no money taken */
    public const string PENDING = 'pending';

    /** taken, flying */
    public const string ACTIVE = 'active';

    public const string CASHED = 'cashed';

    public const string LOST = 'lost';

    /** not taken at take-off (the balance didn't cover it) */
    public const string REJECTED = 'rejected';

    public const string CANCELLED = 'cancelled';

    public string $status = self::PENDING;

    /** the multiplier cashed out at */
    public float $x = 0.0;

    public float $win = 0.0;

    /**
     * @param  int  $slot  the client's bet button / position
     * @param  array<string, mixed>  $meta  what the wire wants to echo back
     */
    public function __construct(
        public readonly int $id,
        public readonly int $slot,
        public readonly float $stake,
        public readonly int $round,
        public readonly ?float $auto = null,
        public array $meta = [],
    ) {}

    public function open(): bool
    {
        return $this->status === self::PENDING || $this->status === self::ACTIVE;
    }
}
