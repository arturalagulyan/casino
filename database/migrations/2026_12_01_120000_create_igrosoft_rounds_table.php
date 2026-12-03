<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Igrosoft outcome library: whole rounds recorded on a Betboy demo session
        // (`igrosoft:sample`) at 1 credit a line on every line. Igrosoft's server
        // settles a round — bonus games, free games — in its `start` reply; a spin
        // on our side serves one of them, credits × the player's bet a line.
        Schema::create('igrosoft_rounds', function (Blueprint $table) {
            $table->id();
            $table->string('game_key', 64);                  // Betboy game id, e.g. crazy_monkey_original_html
            $table->unsignedInteger('bet');                  // total bet recorded at, credits (= lines)
            $table->unsignedInteger('win');                  // round total, credits
            $table->boolean('feature')->default(false);      // bonus game / free games / super game
            $table->json('steps');                           // [{cmd, req, reply}, …] — `start`, then any super-game step
            $table->timestamp('created_at')->nullable();
            $table->index(['game_key', 'win']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('igrosoft_rounds');
    }
};
