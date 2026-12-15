<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const OWNERSHIP_TRIGGER_NAMES = [
        'tasks_series_ownership_insert',
        'tasks_series_ownership_update',
        'task_series_tasks_ownership_update',
    ];

    private const OWNERSHIP_INDEXES = [
        'task_series' => 'task_series_user_id_pet_id_index',
        'tasks' => 'tasks_user_id_pet_id_index',
    ];

    private const TASK_SERIES_PARENT_INDEX = 'task_series_user_id_pet_id_id_unique';

    private const TASK_SERIES_TASK_INDEX = 'tasks_task_series_ownership_index';

    private const TASK_SERIES_TASK_FOREIGN_KEY = 'tasks_task_series_ownership_foreign';

    private const TASK_SERIES_CHECK_NAME = 'tasks_series_ownership_check';

    private const TASK_SERIES_HELPER_COLUMNS = [
        'task_series_user_id',
        'task_series_pet_id',
        'task_series_ownership_guard',
    ];

    /**
     * Run the migrations.
     *
     * Suspend writes affecting Pets, Tasks, and TaskSeries before running this
     * migration. MySQL does not make this sequence of DDL statements atomic;
     * partial failures require manual schema recovery.
     */
    public function up(): void
    {
        $this->assertSupportedDriver();
        $this->assertExpectedOwnershipState(applied: false);
        $this->assertNoInconsistentOwnership();

        Schema::table('pets', function (Blueprint $table): void {
            $table->unique(['user_id', 'id'], 'pets_user_id_id_unique');
        });

        Schema::table('task_series', function (Blueprint $table): void {
            $table->index(['user_id', 'pet_id'], self::OWNERSHIP_INDEXES['task_series']);
            $table->unique(['user_id', 'pet_id', 'id'], self::TASK_SERIES_PARENT_INDEX);
            $table->foreign(['user_id', 'pet_id'], 'task_series_user_id_pet_id_foreign')
                ->references(['user_id', 'id'])
                ->on('pets')
                ->cascadeOnDelete();
            $table->dropForeign(['user_id']);
            $table->dropForeign(['pet_id']);
        });

        Schema::table('tasks', function (Blueprint $table): void {
            $table->index(['user_id', 'pet_id'], self::OWNERSHIP_INDEXES['tasks']);
            $table->foreign(['user_id', 'pet_id'], 'tasks_user_id_pet_id_foreign')
                ->references(['user_id', 'id'])
                ->on('pets')
                ->cascadeOnDelete();
            $table->dropForeign(['user_id']);
            $table->dropForeign(['pet_id']);
        });

        Schema::table('tasks', function (Blueprint $table): void {
            $table->unsignedBigInteger('task_series_user_id')->nullable();
            $table->unsignedBigInteger('task_series_pet_id')->nullable();
        });

        $this->backfillTaskSeriesOwnership();

        Schema::table('tasks', function (Blueprint $table): void {
            $table->index(
                ['task_series_user_id', 'task_series_pet_id', 'task_series_id'],
                self::TASK_SERIES_TASK_INDEX,
            );
            $table->foreign(
                ['task_series_user_id', 'task_series_pet_id', 'task_series_id'],
                self::TASK_SERIES_TASK_FOREIGN_KEY,
            )
                ->references(['user_id', 'pet_id', 'id'])
                ->on('task_series')
                ->nullOnDelete();
            $table->dropForeign(['task_series_id']);
        });

        $this->addTaskSeriesOwnershipCheck();

        $this->assertExpectedOwnershipState(applied: true, ddlMayHaveRun: true);
        $this->assertNoInconsistentOwnership(ddlMayHaveRun: true);
    }

    /**
     * Reverse the migrations.
     *
     * Suspend writes affecting Pets, Tasks, and TaskSeries before rolling
     * back as well. A partial failure requires manual schema recovery.
     */
    public function down(): void
    {
        $this->assertSupportedDriver();
        $this->assertExpectedOwnershipState(applied: true);
        $this->assertNoInconsistentOwnership();
        $this->dropTaskSeriesOwnershipCheck();

        Schema::table('tasks', function (Blueprint $table): void {
            $this->dropForeign(
                $table,
                self::TASK_SERIES_TASK_FOREIGN_KEY,
                ['task_series_user_id', 'task_series_pet_id', 'task_series_id'],
            );
            $table->foreign('task_series_id', 'tasks_task_series_id_foreign')
                ->references('id')
                ->on('task_series')
                ->nullOnDelete();

            $this->dropForeign($table, 'tasks_user_id_pet_id_foreign', ['user_id', 'pet_id']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('pet_id')->references('id')->on('pets')->cascadeOnDelete();

            $table->dropIndex(self::TASK_SERIES_TASK_INDEX);
            $table->dropIndex(self::OWNERSHIP_INDEXES['tasks']);
            $table->dropColumn(self::TASK_SERIES_HELPER_COLUMNS);
        });

        Schema::table('task_series', function (Blueprint $table): void {
            $this->dropForeign($table, 'task_series_user_id_pet_id_foreign', ['user_id', 'pet_id']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('pet_id')->references('id')->on('pets')->cascadeOnDelete();

            $table->dropIndex(self::OWNERSHIP_INDEXES['task_series']);
            $table->dropUnique(self::TASK_SERIES_PARENT_INDEX);
        });

        Schema::table('pets', function (Blueprint $table): void {
            $table->dropUnique('pets_user_id_id_unique');
        });

        $this->assertExpectedOwnershipState(applied: false, ddlMayHaveRun: true);
    }

    /**
     * @param  list<string>  $columns
     */
    private function dropForeign(Blueprint $table, string $name, array $columns): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $table->dropForeign($columns);

            return;
        }

        $table->dropForeign($name);
    }

    private function assertExpectedOwnershipState(bool $applied, bool $ddlMayHaveRun = false): void
    {
        $petCompositeIndexes = collect(Schema::getIndexes('pets'))
            ->filter(static fn (array $index): bool => $index['unique']
                && array_map('strtolower', $index['columns']) === ['user_id', 'id']);
        $petCompositeIndexPresent = $petCompositeIndexes->contains(
            static fn (array $index): bool => $index['name'] === 'pets_user_id_id_unique',
        );
        $petCompositeIndexCount = $petCompositeIndexes->count();

        $taskSeriesOwnershipIndexState = $this->indexState(
            'task_series',
            self::OWNERSHIP_INDEXES['task_series'],
            ['user_id', 'pet_id'],
        );
        $tasksOwnershipIndexState = $this->indexState(
            'tasks',
            self::OWNERSHIP_INDEXES['tasks'],
            ['user_id', 'pet_id'],
        );
        $taskSeriesParentIndexState = $this->indexState(
            'task_series',
            self::TASK_SERIES_PARENT_INDEX,
            ['user_id', 'pet_id', 'id'],
            unique: true,
        );
        $taskSeriesTaskIndexState = $this->indexState(
            'tasks',
            self::TASK_SERIES_TASK_INDEX,
            ['task_series_user_id', 'task_series_pet_id', 'task_series_id'],
        );

        $taskSeriesCompositeForeignKeyCount = $this->countForeignKeys(
            'task_series',
            ['user_id', 'pet_id'],
            'pets',
            ['user_id', 'id'],
            'task_series_user_id_pet_id_foreign',
        );
        $tasksCompositeForeignKeyCount = $this->countForeignKeys(
            'tasks',
            ['user_id', 'pet_id'],
            'pets',
            ['user_id', 'id'],
            'tasks_user_id_pet_id_foreign',
        );
        $taskSeriesUserForeignKeyCount = $this->countForeignKeys(
            'task_series',
            ['user_id'],
            'users',
            ['id'],
            'task_series_user_id_foreign',
        );
        $taskSeriesPetForeignKeyCount = $this->countForeignKeys(
            'task_series',
            ['pet_id'],
            'pets',
            ['id'],
            'task_series_pet_id_foreign',
        );
        $tasksUserForeignKeyCount = $this->countForeignKeys(
            'tasks',
            ['user_id'],
            'users',
            ['id'],
            'tasks_user_id_foreign',
        );
        $tasksPetForeignKeyCount = $this->countForeignKeys(
            'tasks',
            ['pet_id'],
            'pets',
            ['id'],
            'tasks_pet_id_foreign',
        );
        $legacyTaskSeriesForeignKeyCount = $this->countForeignKeys(
            'tasks',
            ['task_series_id'],
            'task_series',
            ['id'],
            'tasks_task_series_id_foreign',
            'set null',
        );
        $taskSeriesTaskForeignKeyCount = $this->countForeignKeys(
            'tasks',
            ['task_series_user_id', 'task_series_pet_id', 'task_series_id'],
            'task_series',
            ['user_id', 'pet_id', 'id'],
            self::TASK_SERIES_TASK_FOREIGN_KEY,
            'set null',
        );
        $taskSeriesAssociationForeignKeyCount = $this->countForeignKeysTouchingColumns(
            'tasks',
            ['task_series_id', 'task_series_user_id', 'task_series_pet_id'],
        );
        $taskSeriesOwnershipForeignKeyCount = $this->countOwnershipForeignKeys('task_series');
        $tasksOwnershipForeignKeyCount = $this->countOwnershipForeignKeys('tasks');

        $helperColumnCount = count(array_intersect(
            self::TASK_SERIES_HELPER_COLUMNS,
            Schema::getColumnListing('tasks'),
        ));
        $checkState = $this->taskSeriesOwnershipCheckState();
        $ownershipTriggers = $this->existingOwnershipTriggers();

        $isOriginalState = $petCompositeIndexCount === 0
            && $taskSeriesOwnershipIndexState === 'missing'
            && $tasksOwnershipIndexState === 'missing'
            && $taskSeriesParentIndexState === 'missing'
            && $taskSeriesTaskIndexState === 'missing'
            && $taskSeriesCompositeForeignKeyCount === 0
            && $tasksCompositeForeignKeyCount === 0
            && $taskSeriesTaskForeignKeyCount === 0
            && $taskSeriesAssociationForeignKeyCount === 1
            && $legacyTaskSeriesForeignKeyCount === 1
            && $taskSeriesOwnershipForeignKeyCount === 2
            && $tasksOwnershipForeignKeyCount === 2
            && $taskSeriesUserForeignKeyCount === 1
            && $taskSeriesPetForeignKeyCount === 1
            && $tasksUserForeignKeyCount === 1
            && $tasksPetForeignKeyCount === 1
            && $helperColumnCount === 0
            && $checkState === 'missing'
            && $ownershipTriggers === [];

        $isAppliedState = $petCompositeIndexPresent
            && $petCompositeIndexCount === 1
            && $taskSeriesOwnershipIndexState === 'valid'
            && $tasksOwnershipIndexState === 'valid'
            && $taskSeriesParentIndexState === 'valid'
            && $taskSeriesTaskIndexState === 'valid'
            && $taskSeriesCompositeForeignKeyCount === 1
            && $tasksCompositeForeignKeyCount === 1
            && $taskSeriesTaskForeignKeyCount === 1
            && $taskSeriesAssociationForeignKeyCount === 1
            && $legacyTaskSeriesForeignKeyCount === 0
            && $taskSeriesOwnershipForeignKeyCount === 1
            && $tasksOwnershipForeignKeyCount === 1
            && $taskSeriesUserForeignKeyCount === 0
            && $taskSeriesPetForeignKeyCount === 0
            && $tasksUserForeignKeyCount === 0
            && $tasksPetForeignKeyCount === 0
            && $helperColumnCount === count(self::TASK_SERIES_HELPER_COLUMNS)
            && $checkState === 'valid'
            && $ownershipTriggers === [];

        if (($applied && $isAppliedState) || (! $applied && $isOriginalState)) {
            return;
        }

        if (! $applied && $isAppliedState) {
            throw new RuntimeException(
                'Task ownership constraints are already fully applied, but this migration is pending. '
                .'No DDL was attempted. Reconcile the migrations table with the schema before proceeding.',
            );
        }

        if ($applied && $isOriginalState) {
            throw new RuntimeException(
                'Task ownership schema is in its original state, but rollback was requested. '
                .'No rollback DDL was attempted.',
            );
        }

        $state = sprintf(
            'pets composite unique indexes=%d (expected name present=%s), task_series composite FKs=%d, '
            .'tasks composite FKs=%d, series association FKs=%d (expected 1), legacy series FKs=%d, '
            .'ownership indexes task_series=%s, tasks=%s, parent=%s, series association=%s, '
            .'ownership FKs task_series=%d (expected 2 or 1), tasks=%d (expected 2 or 1), '
            .'legacy simple ownership FKs=%d/4, helper columns=%d/%d, check=%s, legacy triggers=%s',
            $petCompositeIndexCount,
            $petCompositeIndexPresent ? 'yes' : 'no',
            $taskSeriesCompositeForeignKeyCount,
            $tasksCompositeForeignKeyCount,
            $taskSeriesAssociationForeignKeyCount,
            $legacyTaskSeriesForeignKeyCount,
            $taskSeriesOwnershipIndexState,
            $tasksOwnershipIndexState,
            $taskSeriesParentIndexState,
            $taskSeriesTaskIndexState,
            $taskSeriesOwnershipForeignKeyCount,
            $tasksOwnershipForeignKeyCount,
            $taskSeriesUserForeignKeyCount
                + $taskSeriesPetForeignKeyCount
                + $tasksUserForeignKeyCount
                + $tasksPetForeignKeyCount,
            $helperColumnCount,
            count(self::TASK_SERIES_HELPER_COLUMNS),
            $checkState,
            $ownershipTriggers === [] ? 'none' : implode(', ', $ownershipTriggers),
        );

        $expectedState = $applied ? 'fully applied' : 'original';
        $recoveryMessage = $ddlMayHaveRun
            ? 'DDL has already run in this attempt. Stop and inspect the resulting schema; do not retry automatically.'
            : 'No DDL was attempted in this call. Do not retry automatically; inspect the schema first.';
        throw new RuntimeException(
            "Task ownership migration expected the {$expectedState} schema but detected a partial or ambiguous state "
            ."({$state}). {$recoveryMessage} Manually restore either the complete original schema or the complete "
            .'ownership-constrained schema before proceeding.',
        );
    }

    /**
     * @param  list<string>  $columns
     */
    private function indexState(string $table, string $name, array $columns, bool $unique = false): string
    {
        $indexes = collect(Schema::getIndexes($table))
            ->filter(static fn (array $index): bool => strtolower($index['name']) === strtolower($name))
            ->values();

        if ($indexes->isEmpty()) {
            return 'missing';
        }

        if ($indexes->count() !== 1) {
            return 'duplicated';
        }

        $index = $indexes->first();

        return (bool) $index['unique'] === $unique
            && array_map('strtolower', $index['columns']) === $columns
                ? 'valid'
                : 'unexpected definition';
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $referencedColumns
     */
    private function countForeignKeys(
        string $table,
        array $columns,
        string $referencedTable,
        array $referencedColumns,
        string $expectedName,
        string $onDelete = 'cascade',
    ): int {
        $physicalReferencedTable = strtolower(DB::connection()->getTablePrefix().$referencedTable);
        $matchingForeignKeys = 0;

        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if (
                array_map('strtolower', $foreignKey['columns']) === $columns
                && strtolower($foreignKey['foreign_table']) === $physicalReferencedTable
                && array_map('strtolower', $foreignKey['foreign_columns']) === $referencedColumns
                && strtolower((string) $foreignKey['on_delete']) === $onDelete
                && ($foreignKey['name'] === null || strtolower($foreignKey['name']) === $expectedName)
            ) {
                $matchingForeignKeys++;
            }
        }

        return $matchingForeignKeys;
    }

    /**
     * @param  list<string>  $columns
     */
    private function countForeignKeysTouchingColumns(string $table, array $columns): int
    {
        $columns = array_map('strtolower', $columns);

        return collect(Schema::getForeignKeys($table))
            ->filter(static fn (array $foreignKey): bool => array_intersect(
                array_map('strtolower', $foreignKey['columns']),
                $columns,
            ) !== [])
            ->count();
    }

    /**
     * @return list<string>
     */
    private function existingOwnershipTriggers(): array
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return DB::table('sqlite_master')
                ->where('type', 'trigger')
                ->whereIn('name', self::OWNERSHIP_TRIGGER_NAMES)
                ->orderBy('name')
                ->pluck('name')
                ->all();
        }

        return DB::table('information_schema.TRIGGERS')
            ->where('TRIGGER_SCHEMA', DB::connection()->getDatabaseName())
            ->whereIn('TRIGGER_NAME', self::OWNERSHIP_TRIGGER_NAMES)
            ->orderBy('TRIGGER_NAME')
            ->pluck('TRIGGER_NAME')
            ->all();
    }

    private function taskSeriesOwnershipCheckState(): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $tableName = DB::connection()->getTablePrefix().'tasks';
            $definition = DB::table('sqlite_master')
                ->where('type', 'table')
                ->where('name', $tableName)
                ->value('sql');

            if (! is_string($definition)) {
                return 'missing';
            }

            $normalizedDefinition = $this->normalizeSql($definition);
            $normalizedName = $this->normalizeSql(self::TASK_SERIES_CHECK_NAME);
            $constraintMarker = 'constraint'.$normalizedName.'check';
            $constraintCount = substr_count($normalizedDefinition, $constraintMarker);

            if ($constraintCount === 0) {
                return 'missing';
            }

            return $constraintCount === 1 && str_contains(
                $normalizedDefinition,
                $this->normalizeSql($this->taskSeriesOwnershipCheckExpression()),
            ) ? 'valid' : 'unexpected definition';
        }

        $schema = DB::connection()->getDatabaseName();
        $constraints = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', $schema)
            ->where('TABLE_NAME', DB::connection()->getTablePrefix().'tasks')
            ->where('CONSTRAINT_NAME', self::TASK_SERIES_CHECK_NAME)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->get(['CONSTRAINT_NAME', 'ENFORCED']);

        if ($constraints->isEmpty()) {
            return 'missing';
        }

        if ($constraints->count() !== 1 || strtoupper((string) $constraints->first()->ENFORCED) !== 'YES') {
            return 'unexpected definition';
        }

        $checkClause = DB::table('information_schema.CHECK_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', $schema)
            ->where('CONSTRAINT_NAME', self::TASK_SERIES_CHECK_NAME)
            ->value('CHECK_CLAUSE');

        return is_string($checkClause)
            && $this->normalizeSql($checkClause) === $this->normalizeSql($this->taskSeriesOwnershipCheckExpression())
                ? 'valid'
                : 'unexpected definition';
    }

    private function normalizeSql(string $sql): string
    {
        return (string) preg_replace('/[`"\\s()]+/', '', strtolower($sql));
    }

    private function taskSeriesOwnershipCheckExpression(): string
    {
        $grammar = DB::connection()->getQueryGrammar();
        $guard = $grammar->wrap('task_series_ownership_guard');
        $seriesId = $grammar->wrap('task_series_id');
        $seriesUserId = $grammar->wrap('task_series_user_id');
        $seriesPetId = $grammar->wrap('task_series_pet_id');
        $userId = $grammar->wrap('user_id');
        $petId = $grammar->wrap('pet_id');

        return "{$guard} = 1 AND ("
            ."({$seriesId} IS NULL AND {$seriesUserId} IS NULL AND {$seriesPetId} IS NULL)"
            .' OR '
            ."({$seriesId} IS NOT NULL AND {$seriesUserId} IS NOT NULL AND {$seriesPetId} IS NOT NULL"
            ." AND {$seriesUserId} = {$userId} AND {$seriesPetId} = {$petId})"
            .')';
    }

    private function backfillTaskSeriesOwnership(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement(<<<'SQL'
                UPDATE tasks
                SET task_series_user_id = (
                        SELECT user_id FROM task_series WHERE task_series.id = tasks.task_series_id
                    ),
                    task_series_pet_id = (
                        SELECT pet_id FROM task_series WHERE task_series.id = tasks.task_series_id
                    )
                WHERE task_series_id IS NOT NULL
                SQL);

            return;
        }

        DB::statement(<<<'SQL'
            UPDATE tasks
            INNER JOIN task_series ON task_series.id = tasks.task_series_id
            SET tasks.task_series_user_id = task_series.user_id,
                tasks.task_series_pet_id = task_series.pet_id
            WHERE tasks.task_series_id IS NOT NULL
            SQL);
    }

    private function addTaskSeriesOwnershipCheck(): void
    {
        $grammar = DB::connection()->getQueryGrammar();
        $table = $grammar->wrapTable('tasks');
        $guard = $grammar->wrap('task_series_ownership_guard');
        $constraint = $grammar->wrap(self::TASK_SERIES_CHECK_NAME);
        $expression = $this->taskSeriesOwnershipCheckExpression();

        if (DB::connection()->getDriverName() === 'sqlite') {
            // SQLite can add a cross-column CHECK without rebuilding tasks by attaching it to this guard column.
            DB::statement(
                "ALTER TABLE {$table} ADD COLUMN {$guard} INTEGER NOT NULL DEFAULT 1 "
                ."CONSTRAINT {$constraint} CHECK ({$expression})",
            );

            return;
        }

        DB::statement(
            "ALTER TABLE {$table} ADD COLUMN {$guard} TINYINT UNSIGNED NOT NULL DEFAULT 1, "
            ."ADD CONSTRAINT {$constraint} CHECK ({$expression}) ENFORCED",
        );
    }

    private function dropTaskSeriesOwnershipCheck(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return;
        }

        $grammar = DB::connection()->getQueryGrammar();
        $table = $grammar->wrapTable('tasks');
        $constraint = $grammar->wrap(self::TASK_SERIES_CHECK_NAME);

        DB::statement("ALTER TABLE {$table} DROP CHECK {$constraint}");
    }

    private function countOwnershipForeignKeys(string $table): int
    {
        $ownershipColumns = ['user_id', 'pet_id'];

        return collect(Schema::getForeignKeys($table))
            ->filter(static fn (array $foreignKey): bool => array_intersect(
                array_map('strtolower', $foreignKey['columns']),
                $ownershipColumns,
            ) !== [])
            ->count();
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

        if (! preg_match('/^8\\./', $serverVersion)) {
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

    private function assertNoInconsistentOwnership(bool $ddlMayHaveRun = false): void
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
        $invalidTaskSeriesSnapshot = false;

        if (Schema::hasColumns('tasks', ['task_series_user_id', 'task_series_pet_id'])) {
            $invalidTaskSeriesSnapshot = DB::table('tasks')
                ->where(function ($query): void {
                    $query->whereNull('task_series_id')
                        ->where(function ($query): void {
                            $query->whereNotNull('task_series_user_id')
                                ->orWhereNotNull('task_series_pet_id');
                        });
                })
                ->orWhere(function ($query): void {
                    $query->whereNotNull('task_series_id')
                        ->where(function ($query): void {
                            $query->whereNull('task_series_user_id')
                                ->orWhereNull('task_series_pet_id')
                                ->orWhereColumn('task_series_user_id', '!=', 'user_id')
                                ->orWhereColumn('task_series_pet_id', '!=', 'pet_id');
                        });
                })
                ->exists();
        }

        if (
            $invalidTaskSeries
            || $invalidTaskOwners
            || $invalidTaskSeriesReferences
            || $invalidTaskSeriesSnapshot
        ) {
            $recoveryMessage = $ddlMayHaveRun
                ? 'DDL has already run in this attempt; stop and inspect the resulting schema before any retry.'
                : 'No DDL was attempted in this call.';

            throw new RuntimeException(
                'Cannot change task ownership constraints while task or task-series ownership is inconsistent. '
                ."Resolve the existing user/pet/series mismatches before proceeding. {$recoveryMessage}",
            );
        }
    }
};
