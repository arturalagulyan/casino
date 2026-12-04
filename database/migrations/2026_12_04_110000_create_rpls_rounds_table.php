<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // rpls outcome library (Aristocrat on wrapper2.html: Pompeii, Wild Splash): whole rounds recorded on a Betboy demo session
        // (`rpls:sample`) at bet 1 — the `get` (its free games in it)
        // ; a spin on our side serves one of them, × the
        // player's bet.
        Schema::create('rpls_rounds', function (Blueprint $table) {
            $table->id();
            $table->string('game_key', 64);                  // Betboy game id, e.g. pompeii, wild_splash
            $table->unsignedInteger('bet');                  // total bet recorded at, cents at bet 1
            $table->unsignedInteger('win');                  // round total, cents
            $table->boolean('feature')->default(false);      // free spins, picks
            $table->json('steps');                           // [{cmd, req, reply}, …] — the get reply
            $table->timestamp('created_at')->nullable();
            $table->index(['game_key', 'win']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rpls_rounds');
    }
};
