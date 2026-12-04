<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Aristocrat outcome library: whole rounds recorded on a Betboy demo session
        // (`aristocrat:sample`) at bet 1 (1 cent a line; the lines are fixed) — the paid spin, then
        // its free spins; a spin on our side serves one of them, × the
        // player's bet.
        Schema::create('aristocrat_rounds', function (Blueprint $table) {
            $table->id();
            $table->string('game_key', 64);                  // Betboy game id, e.g. werewolf_wild_html, geisha_at
            $table->unsignedInteger('bet');                  // total bet recorded at, cents (= lines)
            $table->unsignedInteger('win');                  // round total, cents
            $table->boolean('feature')->default(false);      // free spins
            $table->json('steps');                           // [{cmd, req, reply}, …] — the gameSpin replies
            $table->timestamp('created_at')->nullable();
            $table->index(['game_key', 'win']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aristocrat_rounds');
    }
};
