<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Gaminator outcome library: whole rounds recorded on a Betboy demo session
        // (`gaminator:sample`) at 1 cent a line on every line — the paid spin, then
        // the free games it led to; a spin on our side serves one of them, scaled
        // to the player's bet a line and lines.
        Schema::create('gaminator_rounds', function (Blueprint $table) {
            $table->id();
            $table->string('game_key', 64);                  // Betboy game id, e.g. book_of_ra_classic_html
            $table->unsignedInteger('bet');                  // total bet recorded at, cents (= lines)
            $table->unsignedInteger('win');                  // round total, cents
            $table->boolean('feature')->default(false);      // free games
            $table->json('steps');                           // [{cmd, req, reply}, …] — the spin replies
            $table->timestamp('created_at')->nullable();
            $table->index(['game_key', 'win']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gaminator_rounds');
    }
};
