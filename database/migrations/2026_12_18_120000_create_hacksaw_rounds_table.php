<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Outcome library of Hacksaw Gaming games (Betboy `*_hs`, …), recorded by hacksaw:sample. */
    public function up(): void
    {
        Schema::create('hacksaw_rounds', function (Blueprint $table) {
            $table->id();
            $table->string('game_key', 64);                  // Betboy game id, e.g. magicpiggy_hs
            $table->string('mode', 32)->default('');         // '' or a bought bonus game (bonusGameId)
            $table->unsignedBigInteger('bet');               // cents the round cost at the recorded bet level
            $table->unsignedBigInteger('win');               // round total, cents
            $table->boolean('feature')->default(false);      // a bonus feature played
            $table->json('steps');                           // [{cmd, req, reply}, …]
            $table->timestamp('created_at')->nullable();
            $table->index(['game_key', 'mode', 'win']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hacksaw_rounds');
    }
};
