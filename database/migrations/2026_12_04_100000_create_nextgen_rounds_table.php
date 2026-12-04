<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // NextGen outcome library (Aristocrat on NextGen's client): whole rounds recorded on a Betboy demo session
        // (`nextgen:sample`) at 1 a line / reel — the BET, then
        // its features and free games; a spin on our side serves one of them, × the
        // player's bet.
        Schema::create('nextgen_rounds', function (Blueprint $table) {
            $table->id();
            $table->string('game_key', 64);                  // Betboy game id, e.g. zorro, red_baron_html
            $table->unsignedInteger('bet');                  // total bet recorded at, cents at 1 a line or reel
            $table->unsignedInteger('win');                  // round total, cents
            $table->boolean('feature')->default(false);      // free spins, picks
            $table->json('steps');                           // [{cmd, req, reply}, …] — the GDM payloads
            $table->timestamp('created_at')->nullable();
            $table->index(['game_key', 'win']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nextgen_rounds');
    }
};
