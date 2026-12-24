<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Outcome library of Betsoft games recorded by betsoft:sample (BALANCE in a reply: coins won so far). */
    public function up(): void
    {
        Schema::create('betsoft_rounds', function (Blueprint $table) {
            $table->id();
            $table->string('game_key', 64);                  // Betboy game id, e.g. deadwood_nl
            $table->string('mode', 32)->default('');         // '' or keys:<n> (Enchanted: with n golden keys found)
            $table->unsignedBigInteger('bet');               // cents the round cost at the smallest coin
            $table->unsignedBigInteger('win');               // round total, cents
            $table->boolean('feature')->default(false);      // a bonus feature played
            $table->json('steps');                           // [{cmd, req, reply}, …] (a spin, then its bonus)
            $table->timestamp('created_at')->nullable();
            $table->index(['game_key', 'mode', 'win']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('betsoft_rounds');
    }
};
