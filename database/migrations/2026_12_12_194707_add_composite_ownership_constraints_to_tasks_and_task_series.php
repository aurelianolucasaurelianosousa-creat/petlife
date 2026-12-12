<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Suspend writes affecting Pets, Tasks, and TaskSeries before running this
     * migration. MySQL does not make this sequence of DDL statements atomic,
     * and there is a window between the initial ownership check and creation
     * of all ownership triggers. Writes in that window can introduce
     * inconsistent rows; a partial failure may require manual recovery.
     */
    public function up(): void
    {
        $this->assertSupportedDriver();
        $this->assertNoInconsistentOwnership();

        Schema::table('pets', function (Blueprint $table): void {
            $table->unique(['user_id', 'id'], 'pets_user_id_id_unique');
        });

        Schema::table('task_series', function (Blueprint $table): void {
            $table->foreign(['user_id', 'pet_id'], 'task_series_user_id_pet_id_foreign')
                ->references(['user_id', 'id'])
                ->on('pets')
                ->cascadeOnDelete();
        });

        Schema::table('task_series', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
            $table->dropForeign(['pet_id']);
        });

        Schema::table('tasks', function (Blueprint $table): void {
            $table->foreign(['user_id', 'pet_id'], 'tasks_user_id_pet_id_foreign')
                ->references(['user_id', 'id'])
                ->on('pets')
                ->cascadeOnDelete();
        });

        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
            $table->dropForeign(['pet_id']);
        });

        $this->addTaskSeriesOwnershipTriggers();
        $this->assertNoInconsistentOwnership();
    }

    /**
     * Reverse the migrations.
     *
     * Suspend writes affecting Pets, Tasks, and TaskSeries before rolling
     * back as well. MySQL does not make this sequence of DDL statements
     * atomic, so a partial failure may require manual schema recovery.
     */
    public function down(): void
    {
        $this->assertSupportedDriver();
        $this->assertNoInconsistentOwnership();

        Schema::table('tasks', function (Blueprint $table): void {
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('pet_id')->references('id')->on('pets')->cascadeOnDelete();
        });

        Schema::table('task_series', function (Blueprint $table): void {
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('pet_id')->references('id')->on('pets')->cascadeOnDelete();
        });

        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropForeign('tasks_user_id_pet_id_foreign');
        });

        Schema::table('task_series', function (Blueprint $table): void {
            $table->dropForeign('task_series_user_id_pet_id_foreign');
        });

        Schema::table('pets', function (Blueprint $table): void {
            $table->dropUnique('pets_user_id_id_unique');
        });

        $this->dropTaskSeriesOwnershipTriggers();
    }

    private function assertSupportedDriver(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $foreignKeysEnabled = (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys === 1;

            if (! $foreignKeysEnabled) {
                throw new RuntimeException('Task ownership constraints require SQLite foreign keys to be enabled.');
            }

            return;
        }

        if ($driver !== 'mysql') {
            throw new RuntimeException(
                "Task ownership constraints support only SQLite and MySQL 8 with InnoDB; [{$driver}] is unsupported.",
            );
        }

        $serverVersion = (string) DB::selectOne('SELECT VERSION() AS version')->version;

        if (! preg_match('/^8\./', $serverVersion)) {
            throw new RuntimeException(
                "Task ownership constraints require MySQL 8; detected server version [{$serverVersion}].",
            );
        }

        $databaseName = DB::connection()->getDatabaseName();
        $tableEngines = DB::table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', $databaseName)
            ->whereIn('TABLE_NAME', ['pets', 'task_series', 'tasks'])
            ->pluck('ENGINE', 'TABLE_NAME');

        if (
            $tableEngines->count() !== 3
            || $tableEngines->contains(fn ($engine): bool => strtolower((string) $engine) !== 'innodb')
        ) {
            throw new RuntimeException('Task ownership constraints require pets, task_series, and tasks to use InnoDB.');
        }
    }

    private function assertNoInconsistentOwnership(): void
    {
        $invalidTaskSeries = DB::table('task_series')
            ->join('pets', 'pets.id', '=', 'task_series.pet_id')
            ->whereColumn('task_series.user_id', '!=', 'pets.user_id')
            ->exists();
        $invalidTaskOwners = DB::table('tasks')
            ->join('pets', 'pets.id', '=', 'tasks.pet_id')
            ->whereColumn('tasks.user_id', '!=', 'pets.user_id')
            ->exists();
        $invalidTaskSeriesReferences = DB::table('tasks')
            ->join('task_series', 'task_series.id', '=', 'tasks.task_series_id')
            ->where(function ($query): void {
                $query->whereColumn('tasks.user_id', '!=', 'task_series.user_id')
                    ->orWhereColumn('tasks.pet_id', '!=', 'task_series.pet_id');
            })
            ->exists();

        if ($invalidTaskSeries || $invalidTaskOwners || $invalidTaskSeriesReferences) {
            throw new RuntimeException(
                'Cannot change task ownership constraints while task or task-series ownership is inconsistent. '
                .'Resolve the existing user/pet/series mismatches and retry this migration.',
            );
        }
    }

    private function addTaskSeriesOwnershipTriggers(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER tasks_series_ownership_insert
                BEFORE INSERT ON tasks
                FOR EACH ROW
                WHEN NEW.task_series_id IS NOT NULL
                    AND NOT EXISTS (
                        SELECT 1 FROM task_series
                        WHERE id = NEW.task_series_id
                            AND user_id = NEW.user_id
                            AND pet_id = NEW.pet_id
                    )
                BEGIN
                    SELECT RAISE(ABORT, 'Task series owner/pet mismatch');
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER tasks_series_ownership_update
                BEFORE UPDATE OF user_id, pet_id, task_series_id ON tasks
                FOR EACH ROW
                WHEN NEW.task_series_id IS NOT NULL
                    AND NOT EXISTS (
                        SELECT 1 FROM task_series
                        WHERE id = NEW.task_series_id
                            AND user_id = NEW.user_id
                            AND pet_id = NEW.pet_id
                    )
                BEGIN
                    SELECT RAISE(ABORT, 'Task series owner/pet mismatch');
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER task_series_tasks_ownership_update
                BEFORE UPDATE OF user_id, pet_id ON task_series
                FOR EACH ROW
                WHEN EXISTS (
                    SELECT 1 FROM tasks
                    WHERE task_series_id = OLD.id
                        AND (user_id != NEW.user_id OR pet_id != NEW.pet_id)
                )
                BEGIN
                    SELECT RAISE(ABORT, 'Task series owner/pet mismatch');
                END
                SQL);

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER tasks_series_ownership_insert
            BEFORE INSERT ON tasks
            FOR EACH ROW
            BEGIN
                DECLARE series_user_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE series_pet_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE CONTINUE HANDLER FOR NOT FOUND SET series_user_id = NULL;

                IF NEW.task_series_id IS NOT NULL THEN
                    SELECT user_id, pet_id
                    INTO series_user_id, series_pet_id
                    FROM task_series
                    WHERE id = NEW.task_series_id
                    FOR SHARE;

                    IF series_user_id IS NULL
                        OR series_user_id != NEW.user_id
                        OR series_pet_id != NEW.pet_id THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Task series owner/pet mismatch';
                    END IF;
                END IF;
            END
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER tasks_series_ownership_update
            BEFORE UPDATE ON tasks
            FOR EACH ROW
            BEGIN
                DECLARE series_user_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE series_pet_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE CONTINUE HANDLER FOR NOT FOUND SET series_user_id = NULL;

                IF NOT (NEW.task_series_id <=> OLD.task_series_id)
                    OR NEW.user_id != OLD.user_id
                    OR NEW.pet_id != OLD.pet_id THEN
                    IF NEW.task_series_id IS NOT NULL THEN
                        SELECT user_id, pet_id
                        INTO series_user_id, series_pet_id
                        FROM task_series
                        WHERE id = NEW.task_series_id
                        FOR SHARE;

                        IF series_user_id IS NULL
                            OR series_user_id != NEW.user_id
                            OR series_pet_id != NEW.pet_id THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Task series owner/pet mismatch';
                        END IF;
                    END IF;
                END IF;
            END
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER task_series_tasks_ownership_update
            BEFORE UPDATE ON task_series
            FOR EACH ROW
            BEGIN
                DECLARE mismatched_task_id BIGINT UNSIGNED DEFAULT NULL;
                DECLARE CONTINUE HANDLER FOR NOT FOUND SET mismatched_task_id = NULL;

                IF NEW.user_id != OLD.user_id OR NEW.pet_id != OLD.pet_id THEN
                    SELECT id
                    INTO mismatched_task_id
                    FROM tasks
                    WHERE task_series_id = OLD.id
                        AND (user_id != NEW.user_id OR pet_id != NEW.pet_id)
                    LIMIT 1
                    FOR UPDATE;

                    IF mismatched_task_id IS NOT NULL THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Task series owner/pet mismatch';
                    END IF;
                END IF;
            END
            SQL);
    }

    private function dropTaskSeriesOwnershipTriggers(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS tasks_series_ownership_insert');
        DB::unprepared('DROP TRIGGER IF EXISTS tasks_series_ownership_update');
        DB::unprepared('DROP TRIGGER IF EXISTS task_series_tasks_ownership_update');
    }
};
