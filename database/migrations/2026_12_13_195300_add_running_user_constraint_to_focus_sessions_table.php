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
        $connection = DB::connection();
        $driver = $connection->getDriverName();

        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException(
                "The active Focus session constraint is unsupported for database driver [{$driver}].",
            );
        }

        if (
            $driver === 'sqlite'
            && version_compare($connection->getServerVersion(), '3.31.0', '<')
        ) {
            throw new RuntimeException(
                'SQLite 3.31.0 or newer is required for the active Focus session constraint.',
            );
        }

        $hasDuplicateRunningSessions = DB::table('focus_sessions')
            ->where('status', 'running')
            ->select('user_id')
            ->groupBy('user_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasDuplicateRunningSessions) {
            throw new RuntimeException(
                'Cannot add the active Focus session constraint while users have multiple running sessions.',
            );
        }

        Schema::table('focus_sessions', function (Blueprint $table) {
            $table->unsignedBigInteger('running_user_id')
                ->nullable()
                ->virtualAs("CASE WHEN status = 'running' THEN user_id ELSE NULL END");
            $table->unique('running_user_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('focus_sessions', function (Blueprint $table) {
            $table->dropUnique('focus_sessions_running_user_id_unique');
            $table->dropColumn('running_user_id');
        });
    }
};
