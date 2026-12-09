<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Outcome libraries of Kajot, Konami (Socket.IO and All Aboard) and Mascot games. */
    private const array TABLES = ['kajot_rounds', 'konami_rounds', 'konami_ogs_rounds', 'mascot_rounds'];

    public function up(): void
    {
        // whole rounds recorded on a Betboy demo session (`<provider>:sample`) at the
        // game's smallest stake; a spin on our side serves one, scaled to its stake
        foreach (self::TABLES as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->string('game_key', 64);                  // Betboy game id, e.g. vikings_kjt_html
                $table->string('mode', 32)->default('');         // a bought / chosen variant of the round, '' = a plain spin
                $table->unsignedBigInteger('bet');               // stake recorded at, the provider's units
                $table->unsignedBigInteger('win');               // round total, the same units
                $table->boolean('feature')->default(false);      // free spins / bonus game
                $table->json('steps');                           // [{cmd, req, reply}, …] — the round's exchanges, in order
                $table->timestamp('created_at')->nullable();
                $table->index(['game_key', 'mode', 'win']);
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::dropIfExists($name);
        }
    }
};
