<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Playson outcome library: whole rounds (a spin and the free spins /
        // Hold-and-Win rounds it leads to) recorded on a Betboy demo session
        // (`playson:sample`) at the game's smallest coin. A spin on our side
        // serves one of them — its exact replies, money rescaled to the player's coin.
        Schema::create('playson_rounds', function (Blueprint $table) {
            $table->id();
            $table->string('game_key', 64);                   // Betboy game id, e.g. burning_wins_ps_html
            $table->unsignedInteger('bet_cents');            // total bet recorded at, cents
            $table->unsignedInteger('win_cents');            // round total, cents
            $table->boolean('feature')->default(false);      // more than the one spin
            $table->unsignedSmallInteger('choice')->nullable();   // the free-spins choice made (`<freespin type>`), if any
            $table->bigInteger('start_credit');              // recorded credit (cents) before the bet
            $table->json('steps');                           // [{cmd, req, reply}, …]
            $table->timestamp('created_at')->nullable();
            $table->index(['game_key', 'win_cents']);
            $table->index(['game_key', 'choice']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('playson_rounds');
    }
};
