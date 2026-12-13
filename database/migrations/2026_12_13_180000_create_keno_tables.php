<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keno Austria: one shared draw every 180 s (round = its draw time / 180) and the
 * tickets players place on the next one — see KenoServer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('keno_draws', function (Blueprint $table) {
            $table->unsignedBigInteger('round')->primary();
            $table->json('numbers');                 // 20 of 1–80, in draw order
            $table->timestamp('drawn_at');
        });

        Schema::create('keno_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('round');
            $table->json('numbers');                 // 1–10 picks, ascending
            $table->decimal('stake', 12, 2);
            $table->unsignedTinyInteger('hits')->nullable();
            $table->decimal('payout', 14, 2)->nullable();   // known at the draw, paid at settlement
            $table->string('status', 8)->default('OPEN');   // OPEN, WON, LOST
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();
            $table->index(['round', 'status']);
            $table->index(['user_id', 'game_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('keno_tickets');
        Schema::dropIfExists('keno_draws');
    }
};
