<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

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

    private const TASK_SERIES_OWNERSHIP_CHECK = 'tasks_series_ownership_check';

    private const TASK_SERIES_HELPER_COLUMNS = [
        'task_series_user_id',
        'task_series_pet_id',
    ];

    private const SQLITE_TASKS_REBUILD_TABLE = 'tasks_ownership_rebuild_tmp';

    private const SQLITE_TASKS_BACKUP_TABLE = 'tasks_ownership_rebuild_old';

    private const TASKS_COLUMNS = [
        'id',
        'user_id',
        'pet_id',
        'task_series_id',
        'occurrence_number',
        'title',
        'description',
        'scheduled_date',
        'scheduled_time',
        'status',
        'completed_at',
        'cancelled_at',
        'created_at',
        'updated_at',
        'task_series_user_id',
        'task_series_pet_id',
    ];

    /**
     * Run the migrations.
     *
     * Suspend writes affecting Pets, Tasks, and TaskSeries before running this
     * migration. MySQL DDL is not atomic, and SQLite needs foreign keys
     * temporarily disabled to rebuild tasks with its CHECK constraint.
     * Partial failures require manual schema inspection and recovery.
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
                ->restrictOnDelete();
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
        });

        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropIndex(self::OWNERSHIP_INDEXES['tasks']);
            $table->dropColumn(['task_series_user_id', 'task_series_pet_id']);
        });

        Schema::table('tasks', function (Blueprint $table): void {
            $this->dropForeign($table, 'tasks_task_series_id_foreign', ['task_series_id']);
        });

        Schema::table('task_series', function (Blueprint $table): void {
            $this->dropForeign($table, 'task_series_user_id_pet_id_foreign', ['user_id', 'pet_id']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('pet_id')->references('id')->on('pets')->cascadeOnDelete();

            $table->dropIndex(self::OWNERSHIP_INDEXES['task_series']);
            $table->dropUnique(self::TASK_SERIES_PARENT_INDEX);
        });

        Schema::table('tasks', function (Blueprint $table): void {
            $table->foreign('task_series_id', 'tasks_task_series_id_foreign')
                ->references('id')
                ->on('task_series')
                ->nullOnDelete();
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
            'restrict',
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
        $ownershipCheckState = $this->taskSeriesOwnershipCheckState();
        $legacyGuardArtifactsPresent = Schema::hasTable('task_series_ownership_guard_values')
            || Schema::hasColumn('tasks', 'task_series_ownership_guard')
            || collect(Schema::getForeignKeys('tasks'))
                ->contains(static fn (array $foreignKey): bool => $foreignKey['name']
                    === 'tasks_series_ownership_guard_foreign');
        $sqliteRebuildArtifactsPresent = DB::connection()->getDriverName() === 'sqlite'
            && (
                Schema::hasTable(self::SQLITE_TASKS_REBUILD_TABLE)
                || Schema::hasTable(self::SQLITE_TASKS_BACKUP_TABLE)
            );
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
            && $ownershipCheckState === 'missing'
            && ! $legacyGuardArtifactsPresent
            && ! $sqliteRebuildArtifactsPresent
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
            && $ownershipCheckState === 'valid'
            && ! $legacyGuardArtifactsPresent
            && ! $sqliteRebuildArtifactsPresent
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
            .'legacy simple ownership FKs=%d/4, helper columns=%d/%d, ownership check=%s, '
            .'legacy guard artifacts=%s, SQLite rebuild artifacts=%s, legacy triggers=%s',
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
            $ownershipCheckState,
            $legacyGuardArtifactsPresent ? 'present' : 'none',
            $sqliteRebuildArtifactsPresent ? 'present' : 'none',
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
                && $this->foreignKeyDeleteRuleMatches((string) $foreignKey['on_delete'], $onDelete)
                && ($foreignKey['name'] === null || strtolower($foreignKey['name']) === $expectedName)
            ) {
                $matchingForeignKeys++;
            }
        }

        return $matchingForeignKeys;
    }

    private function foreignKeyDeleteRuleMatches(string $actualRule, string $expectedRule): bool
    {
        $actualRule = strtolower($actualRule);
        $expectedRule = strtolower($expectedRule);

        if ($expectedRule === 'restrict') {
            return in_array($actualRule, ['restrict', 'no action'], true);
        }

        return $actualRule === $expectedRule;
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
            $definition = DB::table('sqlite_master')
                ->where('type', 'table')
                ->where('name', DB::connection()->getTablePrefix().'tasks')
                ->value('sql');

            if (! is_string($definition)) {
                return 'missing';
            }

            $normalizedDefinition = $this->normalizeSql($definition);
            $constraint = 'constraint'
                .$this->normalizeSql(self::TASK_SERIES_OWNERSHIP_CHECK)
                .'check'
                .$this->normalizeSql($this->taskSeriesOwnershipCheckExpression());

            if (str_contains($normalizedDefinition, $constraint)) {
                return 'valid';
            }

            return str_contains($normalizedDefinition, 'check')
                ? 'unexpected definition'
                : 'missing';
        }

        $schema = DB::connection()->getDatabaseName();
        $constraint = DB::table('information_schema.TABLE_CONSTRAINTS as tc')
            ->join('information_schema.CHECK_CONSTRAINTS as cc', function ($join): void {
                $join->on('cc.CONSTRAINT_SCHEMA', '=', 'tc.CONSTRAINT_SCHEMA')
                    ->on('cc.CONSTRAINT_NAME', '=', 'tc.CONSTRAINT_NAME');
            })
            ->where('tc.CONSTRAINT_SCHEMA', $schema)
            ->where('tc.TABLE_NAME', DB::connection()->getTablePrefix().'tasks')
            ->where('tc.CONSTRAINT_NAME', self::TASK_SERIES_OWNERSHIP_CHECK)
            ->where('tc.CONSTRAINT_TYPE', 'CHECK')
            ->first(['tc.ENFORCED', 'cc.CHECK_CLAUSE']);

        if ($constraint === null) {
            $hasOtherCheck = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->where('CONSTRAINT_SCHEMA', $schema)
                ->where('TABLE_NAME', DB::connection()->getTablePrefix().'tasks')
                ->where('CONSTRAINT_TYPE', 'CHECK')
                ->exists();

            return $hasOtherCheck ? 'unexpected definition' : 'missing';
        }

        return strtoupper((string) $constraint->ENFORCED) === 'YES'
            && $this->normalizeSql((string) $constraint->CHECK_CLAUSE)
                === $this->normalizeSql($this->taskSeriesOwnershipCheckExpression())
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
        $seriesId = $grammar->wrap('task_series_id');
        $seriesUserId = $grammar->wrap('task_series_user_id');
        $seriesPetId = $grammar->wrap('task_series_pet_id');
        $userId = $grammar->wrap('user_id');
        $petId = $grammar->wrap('pet_id');

        return "({$seriesId} IS NULL AND {$seriesUserId} IS NULL AND {$seriesPetId} IS NULL) "
            ."OR ({$seriesId} IS NOT NULL AND {$seriesUserId} IS NOT NULL AND {$seriesPetId} IS NOT NULL "
            ."AND {$seriesUserId} = {$userId} AND {$seriesPetId} = {$petId})";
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
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->rebuildSqliteTasksTable(withOwnershipCheck: true);

            return;
        }

        $grammar = DB::connection()->getSchemaGrammar();
        DB::statement(sprintf(
            'ALTER TABLE %s ADD CONSTRAINT %s CHECK (%s) ENFORCED',
            $grammar->wrapTable('tasks'),
            $grammar->wrap(self::TASK_SERIES_OWNERSHIP_CHECK),
            $this->taskSeriesOwnershipCheckExpression(),
        ));
    }

    private function dropTaskSeriesOwnershipCheck(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->rebuildSqliteTasksTable(withOwnershipCheck: false);

            return;
        }

        $grammar = DB::connection()->getSchemaGrammar();
        DB::statement(sprintf(
            'ALTER TABLE %s DROP CHECK %s',
            $grammar->wrapTable('tasks'),
            $grammar->wrap(self::TASK_SERIES_OWNERSHIP_CHECK),
        ));
    }

    private function rebuildSqliteTasksTable(bool $withOwnershipCheck): void
    {
        $connection = DB::connection();
        $grammar = $connection->getSchemaGrammar();
        $wrap = fn (string $identifier): string => $grammar->wrap($identifier);
        $indexes = Schema::getIndexes('tasks');

        foreach ($indexes as $index) {
            if (($index['primary'] ?? false) || strtolower((string) ($index['type'] ?? 'btree')) === 'btree') {
                continue;
            }

            throw new RuntimeException(
                "Cannot rebuild SQLite tasks table with unsupported index type [{$index['type']}].",
            );
        }

        if (
            Schema::hasTable(self::SQLITE_TASKS_REBUILD_TABLE)
            || Schema::hasTable(self::SQLITE_TASKS_BACKUP_TABLE)
        ) {
            throw new RuntimeException(
                'SQLite tasks table rebuild artifacts already exist. Preserve the schema and inspect them manually.',
            );
        }

        $definitions = [
            $wrap('id').' INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL',
            $wrap('user_id').' INTEGER NOT NULL',
            $wrap('pet_id').' INTEGER NOT NULL',
            $wrap('task_series_id').' INTEGER',
            $wrap('occurrence_number').' INTEGER',
            $wrap('title').' VARCHAR(120) NOT NULL',
            $wrap('description').' TEXT',
            $wrap('scheduled_date').' DATE NOT NULL',
            $wrap('scheduled_time').' TIME',
            $wrap('status')." VARCHAR(16) NOT NULL DEFAULT 'pending'",
            $wrap('completed_at').' DATETIME',
            $wrap('cancelled_at').' DATETIME',
            $wrap('created_at').' DATETIME',
            $wrap('updated_at').' DATETIME',
            $wrap('task_series_user_id').' INTEGER',
            $wrap('task_series_pet_id').' INTEGER',
            sprintf(
                'CONSTRAINT %s FOREIGN KEY (%s, %s) REFERENCES %s (%s, %s) ON DELETE CASCADE',
                $wrap('tasks_user_id_pet_id_foreign'),
                $wrap('user_id'),
                $wrap('pet_id'),
                $grammar->wrapTable('pets'),
                $wrap('user_id'),
                $wrap('id'),
            ),
            sprintf(
                'CONSTRAINT %s FOREIGN KEY (%s, %s, %s) REFERENCES %s (%s, %s, %s) ON DELETE RESTRICT',
                $wrap(self::TASK_SERIES_TASK_FOREIGN_KEY),
                $wrap('task_series_user_id'),
                $wrap('task_series_pet_id'),
                $wrap('task_series_id'),
                $grammar->wrapTable('task_series'),
                $wrap('user_id'),
                $wrap('pet_id'),
                $wrap('id'),
            ),
        ];

        if ($withOwnershipCheck) {
            $definitions[] = sprintf(
                'CONSTRAINT %s CHECK (%s)',
                $wrap(self::TASK_SERIES_OWNERSHIP_CHECK),
                $this->taskSeriesOwnershipCheckExpression(),
            );
        }

        $physicalTable = $connection->getTablePrefix().'tasks';
        $previousSequence = $this->sqliteSequenceFor($physicalTable);
        $foreignKeysEnabled = (int) $connection->selectOne('PRAGMA foreign_keys')->foreign_keys === 1;
        $connection->statement('PRAGMA foreign_keys = OFF');

        try {
            $connection->transaction(function () use (
                $connection,
                $grammar,
                $definitions,
                $indexes,
                $physicalTable,
                $previousSequence,
            ): void {
                $legacyAlterTable = (int) $connection->selectOne('PRAGMA legacy_alter_table')->legacy_alter_table;
                $connection->statement('PRAGMA legacy_alter_table = ON');

                try {
                    $connection->statement(sprintf(
                        'CREATE TABLE %s (%s)',
                        $grammar->wrapTable(self::SQLITE_TASKS_REBUILD_TABLE),
                        implode(', ', $definitions),
                    ));
                    $connection->table(self::SQLITE_TASKS_REBUILD_TABLE)->insertUsing(
                        self::TASKS_COLUMNS,
                        $connection->table('tasks')->select(self::TASKS_COLUMNS),
                    );

                    Schema::rename('tasks', self::SQLITE_TASKS_BACKUP_TABLE);
                    Schema::rename(self::SQLITE_TASKS_REBUILD_TABLE, 'tasks');
                    Schema::drop(self::SQLITE_TASKS_BACKUP_TABLE);

                    foreach ($indexes as $index) {
                        if ($index['primary'] ?? false) {
                            continue;
                        }

                        Schema::table('tasks', function (Blueprint $table) use ($index): void {
                            if ($index['unique']) {
                                $table->unique($index['columns'], $index['name']);

                                return;
                            }

                            $table->index($index['columns'], $index['name']);
                        });
                    }

                    $this->preserveSqliteSequence(
                        $physicalTable,
                        $previousSequence,
                        $this->sqliteSequenceFor($physicalTable),
                    );
                } finally {
                    $connection->statement(
                        'PRAGMA legacy_alter_table = '.($legacyAlterTable === 1 ? 'ON' : 'OFF'),
                    );
                }
            });
        } finally {
            $connection->statement(
                'PRAGMA foreign_keys = '.($foreignKeysEnabled ? 'ON' : 'OFF'),
            );
        }
    }

    private function sqliteSequenceFor(string $physicalTable): ?int
    {
        $sequence = DB::selectOne(
            'SELECT seq FROM sqlite_sequence WHERE name = ?',
            [$physicalTable],
        );

        return $sequence === null ? null : (int) $sequence->seq;
    }

    private function preserveSqliteSequence(
        string $physicalTable,
        ?int $previousSequence,
        ?int $rebuiltSequence,
    ): void {
        if ($previousSequence === null) {
            return;
        }

        $sequence = max($previousSequence, $rebuiltSequence ?? 0);

        DB::statement('DELETE FROM sqlite_sequence WHERE name = ?', [$physicalTable]);
        DB::insert(
            'INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)',
            [$physicalTable, $sequence],
        );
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
