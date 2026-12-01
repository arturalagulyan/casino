<?php

namespace App\Services\GamePlay\Crash;

/**
 * One crash client's wire protocol on game:socket: it decodes the client's
 * frames into table calls ({@see CrashTable::placeBet()}, cashOut(), …) and
 * turns the table's events into the frames that client expects.
 */
interface CrashWire
{
    /** Phase timings (ms) and tick rate this client was built for. */
    public function timings(): CrashTimings;

    /** Frames are binary (SmartFox) rather than text. */
    public function binary(): bool;

    /** The socket just opened (e.g. Engine.IO's handshake). */
    public function open(CrashTable $table): void;

    public function message(CrashTable $table, string $frame): void;

    /** A round opened for bets. */
    public function betting(CrashTable $table): void;

    /** The round took off; `$bets` are this round's stakes, taken or rejected. */
    public function takeoff(CrashTable $table, array $bets): void;

    public function tick(CrashTable $table, float $multiplier): void;

    /** The table cashed a bet out by itself (its auto cash-out value reached). */
    public function autoCashedOut(CrashTable $table, CrashBet $bet): void;

    public function crashed(CrashTable $table, float $x): void;

    /** Every few seconds, whatever the phase (keep-alives). */
    public function heartbeat(CrashTable $table): void;
}
