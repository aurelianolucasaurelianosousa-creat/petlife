<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('pet_need_states', function (Blueprint $table) {
            $table->boolean('is_frozen')->default(false);
        });
    }

    /**
     * Pause pet writes and restore archived pets before rollback so frozen values keep their semantics.
     */
    public function down(): void
    {
        if (DB::table('pet_need_states')->where('is_frozen', true)->exists()) {
            throw new RuntimeException(
                'Cannot remove is_frozen while pet need states are frozen. Restore archived pets before rolling back.',
            );
        }

        Schema::table('pet_need_states', function (Blueprint $table) {
            $table->dropColumn('is_frozen');
        });
    }
};
