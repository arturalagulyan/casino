<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Quickspin outcome library: whole rounds recorded on a Betboy demo session
        // (`quickspin:sample`) at the smallest legal bet — the spin, then
        // its free spins and picks; a spin on our side serves one of them, × the
        // player's bet.
        Schema::create('quickspin_rounds', function (Blueprint $table) {
            $table->id();
            $table->string('game_key', 64);                  // Betboy game id, e.g. qso_sevens
            $table->unsignedInteger('bet');                  // total bet recorded at, cents (the smallest legal bet)
            $table->unsignedInteger('win');                  // round total, cents
            $table->boolean('feature')->default(false);      // free spins, picks
            $table->json('steps');                           // [{cmd, req, reply}, …] — the play replies
            $table->timestamp('created_at')->nullable();
            $table->index(['game_key', 'win']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quickspin_rounds');
    }
};
