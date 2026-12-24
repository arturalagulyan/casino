<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Outcome library of Nolimit City games (Betboy `*_nl`), recorded by nolimit:sample. */
    public function up(): void
    {
        Schema::create('nolimit_rounds', function (Blueprint $table) {
            $table->id();
            $table->string('game_key', 64);                  // Betboy game id, e.g. deadwood_nl
            $table->string('mode', 32)->default('');         // '' or a bought feature's id (FREESPIN, BOOSTED_BET…)
            $table->unsignedBigInteger('bet');               // cents the round cost at the recorded bet level
            $table->unsignedBigInteger('win');               // round total, cents
            $table->boolean('feature')->default(false);      // a bonus feature played
            $table->json('steps');                           // [{cmd, req, reply}, …] (a spin, then the free bets it goes on with)
            $table->timestamp('created_at')->nullable();
            $table->index(['game_key', 'mode', 'win']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nolimit_rounds');
    }
};
