<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Suspend pet creation during backfill and validation so a concurrent
        // insert cannot miss both the chunk scan and the final coverage check.
        $driver = DB::connection()->getDriverName();

        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException(
                "Pet inventories are unsupported for database driver [{$driver}].",
            );
        }

        $this->createPetInventories($driver);

        $this->createTaskRewardGrants($driver);

        $this->assertTableColumnsExist('task_reward_grants', [
            'id',
            'task_id',
            'food_added',
            'water_added',
            'created_at',
            'updated_at',
        ]);
        $this->assertUniqueIndexExists('task_reward_grants', 'task_id');
        $this->assertForeignKeyExists('task_reward_grants', 'task_id', 'tasks');
        $this->ensureRewardAddedRangeConstraint($driver);

        DB::table('pets')
            ->select('id')
            ->orderBy('id')
            ->chunkById(500, function ($pets): void {
                $petIds = $pets->pluck('id')->all();
                $existingPetIds = DB::table('pet_inventories')
                    ->whereIn('pet_id', $petIds)
                    ->pluck('pet_id')
                    ->map(static fn (int|string $petId): string => (string) $petId)
                    ->all();

                $now = now();
                $inventories = $pets
                    ->reject(static fn (object $pet): bool => in_array((string) $pet->id, $existingPetIds, true))
                    ->map(static fn (object $pet): array => [
                        'pet_id' => $pet->id,
                        'food_count' => 0,
                        'water_count' => 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])
                    ->all();

                if ($inventories !== []) {
                    DB::table('pet_inventories')->insert($inventories);
                }
            });

        $petsWithoutInventory = DB::table('pets')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('pet_inventories')
                    ->whereColumn('pet_inventories.pet_id', 'pets.id');
            })
            ->exists();

        if ($petsWithoutInventory) {
            throw new RuntimeException(
                'Pet inventory backfill is incomplete; no existing inventory was overwritten. '
                .'Resolve concurrent pet changes or insert errors, then retry the migration.',
            );
        }
    }

    public function down(): void
    {
        foreach (['task_reward_grants', 'pet_inventories'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException(
                    "Cannot roll back [{$table}] because it contains data; "
                    .'export or explicitly archive the data before retrying.',
                );
            }
        }

        Schema::dropIfExists('task_reward_grants');
        Schema::dropIfExists('pet_inventories');
    }

    private function createPetInventories(string $driver): void
    {
        if (! Schema::hasTable('pet_inventories')) {
            if ($driver === 'mysql') {
                Schema::create('pet_inventories', function (Blueprint $table): void {
                    $table->id();
                    $table->foreignId('pet_id')->unique()->constrained()->cascadeOnDelete();
                    $table->unsignedTinyInteger('food_count')->default(0);
                    $table->unsignedTinyInteger('water_count')->default(0);
                    $table->timestamps();
                });
            } else {
                $this->createSqlitePetInventories();
            }
        }

        $this->assertTableColumnsExist('pet_inventories', [
            'id',
            'pet_id',
            'food_count',
            'water_count',
            'created_at',
            'updated_at',
        ]);
        $this->assertUniqueIndexExists('pet_inventories', 'pet_id');
        $this->assertForeignKeyExists('pet_inventories', 'pet_id', 'pets');
        $this->ensureStockRangeConstraint($driver);
    }

    private function createSqlitePetInventories(): void
    {
        $grammar = DB::connection()->getSchemaGrammar();
        DB::statement(sprintf(
            'CREATE TABLE %s (
                %s INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                %s INTEGER NOT NULL UNIQUE,
                %s INTEGER NOT NULL DEFAULT 0 CHECK (%s BETWEEN 0 AND 3 AND %s = CAST(%s AS INTEGER)),
                %s INTEGER NOT NULL DEFAULT 0 CHECK (%s BETWEEN 0 AND 3 AND %s = CAST(%s AS INTEGER)),
                %s DATETIME NULL,
                %s DATETIME NULL,
                FOREIGN KEY (%s) REFERENCES %s (%s) ON DELETE CASCADE
            )',
            $grammar->wrapTable('pet_inventories'),
            $grammar->wrap('id'),
            $grammar->wrap('pet_id'),
            $grammar->wrap('food_count'),
            $grammar->wrap('food_count'),
            $grammar->wrap('food_count'),
            $grammar->wrap('food_count'),
            $grammar->wrap('water_count'),
            $grammar->wrap('water_count'),
            $grammar->wrap('water_count'),
            $grammar->wrap('water_count'),
            $grammar->wrap('created_at'),
            $grammar->wrap('updated_at'),
            $grammar->wrap('pet_id'),
            $grammar->wrapTable('pets'),
            $grammar->wrap('id'),
        ));
    }

    private function createTaskRewardGrants(string $driver): void
    {
        if (Schema::hasTable('task_reward_grants')) {
            return;
        }

        if ($driver === 'mysql') {
            Schema::create('task_reward_grants', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('task_id')->unique()->constrained()->cascadeOnDelete();
                $table->unsignedTinyInteger('food_added')->default(0);
                $table->unsignedTinyInteger('water_added')->default(0);
                $table->timestamps();
            });

            return;
        }

        $grammar = DB::connection()->getSchemaGrammar();
        DB::statement(sprintf(
            'CREATE TABLE %s (
                %s INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                %s INTEGER NOT NULL UNIQUE,
                %s INTEGER NOT NULL DEFAULT 0,
                %s INTEGER NOT NULL DEFAULT 0,
                %s DATETIME NULL,
                %s DATETIME NULL,
                CONSTRAINT %s CHECK (%s IN (0, 1) AND %s IN (0, 1)),
                FOREIGN KEY (%s) REFERENCES %s (%s) ON DELETE CASCADE
            )',
            $grammar->wrapTable('task_reward_grants'),
            $grammar->wrap('id'),
            $grammar->wrap('task_id'),
            $grammar->wrap('food_added'),
            $grammar->wrap('water_added'),
            $grammar->wrap('created_at'),
            $grammar->wrap('updated_at'),
            $grammar->wrap('task_reward_grants_item_range_check'),
            $grammar->wrap('food_added'),
            $grammar->wrap('water_added'),
            $grammar->wrap('task_id'),
            $grammar->wrapTable('tasks'),
            $grammar->wrap('id'),
        ));
    }

    private function ensureRewardAddedRangeConstraint(string $driver): void
    {
        $constraintName = 'task_reward_grants_item_range_check';

        if ($driver === 'mysql') {
            $constraint = DB::selectOne(
                'SELECT tc.TABLE_NAME, tc.CONSTRAINT_TYPE, tc.ENFORCED, cc.CHECK_CLAUSE
                FROM information_schema.TABLE_CONSTRAINTS AS tc
                INNER JOIN information_schema.CHECK_CONSTRAINTS AS cc
                    ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA
                    AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
                WHERE tc.CONSTRAINT_SCHEMA = DATABASE()
                    AND tc.CONSTRAINT_NAME = ?',
                [$constraintName],
            );

            if ($constraint !== null) {
                if (
                    $constraint->TABLE_NAME !== DB::connection()->getTablePrefix().'task_reward_grants'
                    || $constraint->CONSTRAINT_TYPE !== 'CHECK'
                    || strtoupper((string) $constraint->ENFORCED) !== 'YES'
                ) {
                    throw new RuntimeException(
                        'The existing task reward count constraint is on an unexpected table, has an unexpected '
                        .'type, or is not enforced; no schema changes were made.',
                    );
                }

                $clause = strtolower(preg_replace('/[`"\\s()]/', '', (string) $constraint->CHECK_CLAUSE));

                if ($clause !== 'food_addedin0,1andwater_addedin0,1') {
                    throw new RuntimeException(
                        'The existing task reward count check has an unexpected definition; '
                        .'no schema changes were made to it.',
                    );
                }

                return;
            }

            $grammar = DB::connection()->getSchemaGrammar();
            DB::statement(sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s CHECK (%s IN (0, 1) AND %s IN (0, 1))',
                $grammar->wrapTable('task_reward_grants'),
                $grammar->wrap($constraintName),
                $grammar->wrap('food_added'),
                $grammar->wrap('water_added'),
            ));

            return;
        }

        $tableName = DB::connection()->getTablePrefix().'task_reward_grants';
        $definition = DB::selectOne(
            'SELECT sql FROM sqlite_master WHERE type = ? AND name = ?',
            ['table', $tableName],
        );
        $normalizedDefinition = strtolower(preg_replace(
            '/[`"\\s]/',
            '',
            (string) ($definition->sql ?? ''),
        ));

        if (! str_contains(
            $normalizedDefinition,
            'constraint'.$constraintName.'check(food_addedin(0,1)andwater_addedin(0,1))',
        )) {
            throw new RuntimeException(
                'The existing SQLite task_reward_grants table has no expected CHECK constraint for counts 0 or 1; '
                .'SQLite cannot add it in place. Preserve its rows and repair the table manually before retrying.',
            );
        }
    }

    private function ensureStockRangeConstraint(string $driver): void
    {
        $constraintName = 'pet_inventories_stock_range_check';

        if ($driver === 'mysql') {
            $constraint = DB::selectOne(
                'SELECT tc.TABLE_NAME, tc.CONSTRAINT_TYPE, tc.ENFORCED, cc.CHECK_CLAUSE
                FROM information_schema.TABLE_CONSTRAINTS AS tc
                INNER JOIN information_schema.CHECK_CONSTRAINTS AS cc
                    ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA
                    AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
                WHERE tc.CONSTRAINT_SCHEMA = DATABASE()
                    AND tc.CONSTRAINT_NAME = ?',
                [$constraintName],
            );

            if ($constraint !== null) {
                if (
                    $constraint->TABLE_NAME !== DB::connection()->getTablePrefix().'pet_inventories'
                    || $constraint->CONSTRAINT_TYPE !== 'CHECK'
                ) {
                    throw new RuntimeException(
                        'The existing pet inventory stock constraint name is used by an unexpected table or '
                        .'constraint type; no schema changes were made.',
                    );
                }

                $clause = strtolower(preg_replace('/[`"\\s()]/', '', (string) $constraint->CHECK_CLAUSE));

                if ($clause !== 'food_countbetween0and3andwater_countbetween0and3') {
                    throw new RuntimeException(
                        'The existing pet inventory stock check has an unexpected definition; '
                        .'no schema changes were made to it.',
                    );
                }

                if (strtoupper((string) $constraint->ENFORCED) !== 'YES') {
                    throw new RuntimeException(
                        'The existing pet inventory stock check is NOT ENFORCED. '
                        .'Enforce it after validating existing stock values, then retry the migration.',
                    );
                }

                return;
            }

            $grammar = DB::connection()->getSchemaGrammar();
            DB::statement(sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s CHECK (%s BETWEEN 0 AND 3 AND %s BETWEEN 0 AND 3)',
                $grammar->wrapTable('pet_inventories'),
                $grammar->wrap($constraintName),
                $grammar->wrap('food_count'),
                $grammar->wrap('water_count'),
            ));

            return;
        }

        $tableName = DB::connection()->getTablePrefix().'pet_inventories';
        $definition = DB::selectOne(
            'SELECT sql FROM sqlite_master WHERE type = ? AND name = ?',
            ['table', $tableName],
        );
        $normalizedDefinition = strtolower(preg_replace(
            '/[`"\\s()]/',
            '',
            (string) ($definition->sql ?? ''),
        ));

        if (
            ! str_contains($normalizedDefinition, 'food_countbetween0and3')
            || ! str_contains($normalizedDefinition, 'water_countbetween0and3')
        ) {
            throw new RuntimeException(
                'The existing SQLite pet_inventories table has no stock CHECK constraint; '
                .'it must be repaired manually without dropping its data.',
            );
        }
    }

    /**
     * @param  list<string>  $columns
     */
    private function assertTableColumnsExist(string $table, array $columns): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumns($table, $columns)) {
            throw new RuntimeException(
                "The existing [{$table}] table is incomplete; no data was removed. "
                .'Inspect and repair its schema before retrying this migration.',
            );
        }
    }

    private function assertUniqueIndexExists(string $table, string $column): void
    {
        foreach (Schema::getIndexes($table) as $index) {
            $columns = array_map('strtolower', $index['columns']);

            if ($index['unique'] && $columns === [$column]) {
                return;
            }
        }

        throw new RuntimeException(
            "The existing [{$table}] table has no unique index on [{$column}]; "
            .'no data was removed. Inspect and repair its schema before retrying this migration.',
        );
    }

    private function assertForeignKeyExists(string $table, string $column, string $referencedTable): void
    {
        $referencedTable = DB::connection()->getTablePrefix().$referencedTable;

        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if (
                array_map('strtolower', $foreignKey['columns']) === [$column]
                && strtolower($foreignKey['foreign_table']) === strtolower($referencedTable)
                && array_map('strtolower', $foreignKey['foreign_columns']) === ['id']
                && strtolower((string) $foreignKey['on_delete']) === 'cascade'
            ) {
                return;
            }
        }

        throw new RuntimeException(
            "The existing [{$table}] table has no expected cascading foreign key on [{$column}]; "
            .'no data was removed. Inspect and repair its schema before retrying this migration.',
        );
    }
};
