<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Optional per-game manipulation bank. While `is_active` is true every stake in
 * this game feeds `balance` and every win is paid from it, instead of the
 * shop-wide game_banks pool. A game settles against exactly one pool, so
 * there is one balance here rather than a column per App\Enums\BankType.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_own_banks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('game_id')->constrained()->cascadeOnDelete();
            $table->string('currency', 4)->default('EUR');   // App\Enums\Currency

            $table->decimal('balance', 20, 4)->default(0);
            $table->decimal('temp_rtp', 20, 4)->nullable();
            $table->boolean('is_active')->default(false);

            $table->timestamps();
            $table->unique(['game_id', 'currency']);
        });

        $this->grantPermission();
    }

    public function down(): void
    {
        Schema::dropIfExists('game_own_banks');
        DB::table('permissions')->where('slug', 'games.manipulate')->delete();
    }

    /**
     * Existing installs: whoever may manipulate players may manipulate games.
     * (Fresh installs have no permissions yet — the seeder creates this one.)
     */
    private function grantPermission(): void
    {
        $source = DB::table('permissions')->where('slug', 'users.manipulate')->first();

        if (! $source) {
            return;
        }

        DB::table('permissions')->insertOrIgnore([
            'slug' => 'games.manipulate', 'name' => 'Games Manipulate', 'group' => $source->group,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = DB::table('permissions')->where('slug', 'games.manipulate')->value('id');

        foreach (DB::table('permission_role')->where('permission_id', $source->id)->pluck('role_id') as $roleId) {
            DB::table('permission_role')->insertOrIgnore(['permission_id' => $id, 'role_id' => $roleId]);
        }
    }
};
