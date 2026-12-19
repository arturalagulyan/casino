<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Outcome library of Relax Gaming games (Betboy `*_rg`), recorded by relax:sample. */
    public function up(): void
    {
        Schema::create('relax_rounds', function (Blueprint $table) {
            $table->id();
            $table->string('game_key', 64);                  // Betboy game id, e.g. moneytrain2_rg
            $table->string('mode', 32)->default('');         // '' or a bought feature (buy, or its mode: lite1, 0…)
            $table->unsignedBigInteger('bet');               // cents the round cost at the recorded bet level
            $table->unsignedBigInteger('win');               // round total, cents
            $table->boolean('feature')->default(false);      // a bonus feature played
            $table->json('steps');                           // [{cmd, req, reply}, …] (a spin, then each pick)
            $table->timestamp('created_at')->nullable();
            $table->index(['game_key', 'mode', 'win']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('relax_rounds');
    }
};
