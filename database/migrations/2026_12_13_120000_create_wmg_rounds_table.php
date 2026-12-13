<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Outcome library of WMG games (Betboy `*_wmg`), recorded by wmg:sample. */
    public function up(): void
    {
        Schema::create('wmg_rounds', function (Blueprint $table) {
            $table->id();
            $table->string('game_key', 64);                  // Betboy game id, e.g. cashbunny_wmg
            $table->string('mode', 32)->default('');
            $table->unsignedBigInteger('bet');               // stake recorded at, cents
            $table->unsignedBigInteger('win');               // round total, cents (auto-holds played)
            $table->boolean('feature')->default(false);      // a bonus phase
            $table->json('steps');                           // [{cmd, req, reply}, …]
            $table->timestamp('created_at')->nullable();
            $table->index(['game_key', 'mode', 'win']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wmg_rounds');
    }
};
