<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Outcome library of Push Gaming games (Betboy `*_pg`), recorded by pushgaming:sample. */
    public function up(): void
    {
        Schema::create('pushgaming_rounds', function (Blueprint $table) {
            $table->id();
            $table->string('game_key', 64);                  // Betboy game id, e.g. bigbamboo_pg
            $table->string('mode', 32)->default('');         // '' or a bought feature's id (free-spins, ante-bet…; buy)
            $table->unsignedBigInteger('bet');               // cents the round cost at the recorded bet level
            $table->unsignedBigInteger('win');               // round total, cents
            $table->boolean('feature')->default(false);      // a bonus feature played
            $table->json('steps');                           // [{cmd, req, reply}, …] (a spin, then each choice)
            $table->timestamp('created_at')->nullable();
            $table->index(['game_key', 'mode', 'win']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pushgaming_rounds');
    }
};
