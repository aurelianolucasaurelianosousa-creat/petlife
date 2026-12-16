<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function taskOwnershipConstraintsMigration(): Migration
{
    return require database_path(
        'migrations/2026_12_12_194707_add_composite_ownership_constraints_to_tasks_and_task_series.php',
    );
}

it('does not reapply ownership constraints when the complete migration schema already exists', function () {
    expect(fn () => taskOwnershipConstraintsMigration()->up())
        ->toThrow(RuntimeException::class, 'already fully applied');
});

it('enforces task-series ownership with a CHECK constraint instead of triggers', function () {
    $foreignKeys = collect(Schema::getForeignKeys('tasks'))
        ->filter(static fn (array $foreignKey): bool => $foreignKey['columns'] === [
            'task_series_user_id',
            'task_series_pet_id',
            'task_series_id',
        ]);
    $columns = collect(Schema::getColumns('tasks'))->keyBy('name');
    $driver = DB::connection()->getDriverName();
    $check = null;
    $taskDefinition = null;

    if ($driver === 'mysql') {
        $check = DB::table('information_schema.TABLE_CONSTRAINTS as tc')
            ->join('information_schema.CHECK_CONSTRAINTS as cc', function ($join): void {
                $join->on('cc.CONSTRAINT_SCHEMA', '=', 'tc.CONSTRAINT_SCHEMA')
                    ->on('cc.CONSTRAINT_NAME', '=', 'tc.CONSTRAINT_NAME');
            })
            ->where('tc.CONSTRAINT_SCHEMA', DB::connection()->getDatabaseName())
            ->where('tc.TABLE_NAME', DB::connection()->getTablePrefix().'tasks')
            ->where('tc.CONSTRAINT_NAME', 'tasks_series_ownership_check')
            ->first(['tc.CONSTRAINT_TYPE', 'tc.ENFORCED', 'cc.CHECK_CLAUSE']);
    } else {
        $taskDefinition = DB::table('sqlite_master')
            ->where('type', 'table')
            ->where('name', DB::connection()->getTablePrefix().'tasks')
            ->value('sql');
    }

    $triggerNames = [
        'tasks_series_ownership_insert',
        'tasks_series_ownership_update',
        'task_series_tasks_ownership_update',
    ];
    $ownershipTriggers = $driver === 'mysql'
        ? DB::table('information_schema.TRIGGERS')
            ->where('TRIGGER_SCHEMA', DB::connection()->getDatabaseName())
            ->whereIn('TRIGGER_NAME', $triggerNames)
            ->pluck('TRIGGER_NAME')
        : DB::table('sqlite_master')
            ->where('type', 'trigger')
            ->whereIn('name', $triggerNames)
            ->pluck('name');

    expect(Schema::hasColumns('tasks', ['task_series_user_id', 'task_series_pet_id']))->toBeTrue()
        ->and($columns['task_series_user_id']['nullable'])->toBeTrue()
        ->and($columns['task_series_pet_id']['nullable'])->toBeTrue()
        ->and(Schema::hasColumn('tasks', 'task_series_ownership_guard'))->toBeFalse()
        ->and(Schema::hasTable('task_series_ownership_guard_values'))->toBeFalse()
        ->and($foreignKeys)->toHaveCount(1)
        ->and($foreignKeys->first()['foreign_table'])->toBe('task_series')
        ->and($foreignKeys->first()['foreign_columns'])->toBe(['user_id', 'pet_id', 'id'])
        ->and(in_array(strtolower($foreignKeys->first()['on_delete']), ['restrict', 'no action'], true))
        ->toBeTrue()
        ->and($ownershipTriggers)->toBeEmpty();

    if ($driver === 'mysql') {
        expect($check)->not->toBeNull();
        $normalizedCheck = strtolower(preg_replace('/[`"\\s()]/', '', (string) $check->CHECK_CLAUSE));

        expect($check->CONSTRAINT_TYPE)->toBe('CHECK')
            ->and(strtoupper($check->ENFORCED))->toBe('YES')
            ->and($normalizedCheck)->toContain('task_series_idisnull')
            ->and($normalizedCheck)->toContain('task_series_user_idisnull')
            ->and($normalizedCheck)->toContain('task_series_pet_idisnull')
            ->and($normalizedCheck)->toContain('task_series_user_id=user_id')
            ->and($normalizedCheck)->toContain('task_series_pet_id=pet_id');
    } else {
        $normalizedDefinition = strtolower(preg_replace('/[`"\\s()]/', '', (string) $taskDefinition));

        expect($normalizedDefinition)->toContain('constrainttasks_series_ownership_checkcheck')
            ->and($normalizedDefinition)->toContain('task_series_idisnull')
            ->and($normalizedDefinition)->toContain('task_series_user_id=user_id')
            ->and($normalizedDefinition)->toContain('task_series_pet_id=pet_id');
    }
});

it('rejects task-series snapshots that do not match the task owner and pet', function () {
    $owner = User::factory()->create();
    $pet = $owner->pets()->create(['name' => 'Rex', 'species' => 'dog']);
    $otherOwner = User::factory()->create();
    $otherPet = $otherOwner->pets()->create(['name' => 'Tico', 'species' => 'cat']);
    $otherSeries = $otherOwner->taskSeries()->create([
        'pet_id' => $otherPet->id,
        'title' => 'Other owner series',
        'frequency' => 'daily',
        'start_date' => now()->toDateString(),
    ]);

    expect(fn () => DB::table('tasks')->insert([
        'user_id' => $owner->id,
        'pet_id' => $pet->id,
        'task_series_id' => $otherSeries->id,
        'task_series_user_id' => $otherOwner->id,
        'task_series_pet_id' => $otherPet->id,
        'title' => 'Mismatched series task',
        'scheduled_date' => now()->toDateString(),
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::table('tasks')->insert([
        'user_id' => $owner->id,
        'pet_id' => $pet->id,
        'task_series_user_id' => $owner->id,
        'title' => 'Snapshot without series',
        'scheduled_date' => now()->toDateString(),
    ]))->toThrow(QueryException::class);
});

it('preserves tasks and their series links when rolling back ownership constraints', function () {
    $owner = User::factory()->create();
    $pet = $owner->pets()->create(['name' => 'Rex', 'species' => 'dog']);
    $series = $owner->taskSeries()->create([
        'pet_id' => $pet->id,
        'title' => 'Daily care',
        'frequency' => 'daily',
        'start_date' => now()->toDateString(),
    ]);
    $task = $owner->tasks()->create([
        'pet_id' => $pet->id,
        'task_series_id' => $series->id,
        'occurrence_number' => 1,
        'title' => 'Feed pet',
        'scheduled_date' => now()->toDateString(),
    ]);
    expect(DB::table('tasks')->where('id', $task->id)->value('task_series_id'))
        ->toBe($series->id);

    taskOwnershipConstraintsMigration()->down();

    $ownershipCheckExists = DB::connection()->getDriverName() === 'mysql'
        ? DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', DB::connection()->getTablePrefix().'tasks')
            ->where('CONSTRAINT_NAME', 'tasks_series_ownership_check')
            ->exists()
        : str_contains(
            (string) DB::table('sqlite_master')
                ->where('type', 'table')
                ->where('name', DB::connection()->getTablePrefix().'tasks')
                ->value('sql'),
            'tasks_series_ownership_check',
        );

    $restoredSeriesForeignKey = collect(Schema::getForeignKeys('tasks'))
        ->first(static fn (array $foreignKey): bool => $foreignKey['columns'] === ['task_series_id']);

    expect(DB::table('tasks')->where('id', $task->id)->value('task_series_id'))
        ->toBe($series->id)
        ->and($restoredSeriesForeignKey)->not->toBeNull()
        ->and($restoredSeriesForeignKey['foreign_table'])->toBe('task_series')
        ->and($restoredSeriesForeignKey['foreign_columns'])->toBe(['id'])
        ->and(strtolower($restoredSeriesForeignKey['on_delete']))->toBe('set null')
        ->and($ownershipCheckExists)->toBeFalse()
        ->and(Schema::hasTable('task_series_ownership_guard_values'))->toBeFalse()
        ->and(Schema::hasColumns('tasks', ['task_series_user_id', 'task_series_pet_id']))->toBeFalse()
        ->and(Schema::hasColumn('tasks', 'task_series_ownership_guard'))->toBeFalse();
});

it('creates named ownership indexes and preserves preexisting indexes on rollback', function () {
    $migration = taskOwnershipConstraintsMigration();
    $migration->down();

    Schema::table('task_series', function (Blueprint $table): void {
        $table->index(['user_id', 'pet_id'], 'existing_task_series_owner_pet_index');
    });
    Schema::table('tasks', function (Blueprint $table): void {
        $table->index(['user_id', 'pet_id'], 'existing_tasks_owner_pet_index');
    });

    $migration->up();

    expect(Schema::getIndexListing('task_series'))
        ->toContain('task_series_user_id_pet_id_index')
        ->and(Schema::getIndexListing('tasks'))
        ->toContain('tasks_user_id_pet_id_index');

    $migration->down();

    expect(Schema::getIndexListing('task_series'))
        ->toContain('existing_task_series_owner_pet_index')
        ->not->toContain('task_series_user_id_pet_id_index')
        ->and(Schema::getIndexListing('tasks'))
        ->toContain('existing_tasks_owner_pet_index')
        ->not->toContain('tasks_user_id_pet_id_index')
        ->and(Schema::hasTable('task_series_ownership_guard_values'))->toBeFalse()
        ->and(Schema::hasColumns('tasks', ['task_series_user_id', 'task_series_pet_id']))->toBeFalse()
        ->and(Schema::hasColumn('tasks', 'task_series_ownership_guard'))->toBeFalse();
});

it('aborts rollback when an ownership index is missing from the applied schema', function () {
    $taskSeriesForeignKeys = Schema::getForeignKeys('task_series');
    $taskForeignKeys = Schema::getForeignKeys('tasks');
    Schema::table('tasks', function (Blueprint $table): void {
        $table->dropIndex('tasks_user_id_pet_id_index');
    });

    expect(fn () => taskOwnershipConstraintsMigration()->down())
        ->toThrow(RuntimeException::class, 'partial or ambiguous state')
        ->and(Schema::getForeignKeys('task_series'))->toBe($taskSeriesForeignKeys)
        ->and(Schema::getForeignKeys('tasks'))->toBe($taskForeignKeys)
        ->and(Schema::getIndexListing('task_series'))
        ->toContain('task_series_user_id_pet_id_index');
});

it('aborts on partially created ownership indexes without continuing the migration', function () {
    $migration = taskOwnershipConstraintsMigration();
    $migration->down();

    Schema::table('task_series', function (Blueprint $table): void {
        $table->index(['user_id', 'pet_id'], 'task_series_user_id_pet_id_index');
    });

    $petIndexes = Schema::getIndexListing('pets');
    $taskForeignKeys = Schema::getForeignKeys('tasks');
    $seriesForeignKeys = Schema::getForeignKeys('task_series');

    expect(fn () => $migration->up())
        ->toThrow(RuntimeException::class, 'partial or ambiguous state')
        ->and(Schema::getIndexListing('pets'))->toBe($petIndexes)
        ->and(Schema::getForeignKeys('tasks'))->toBe($taskForeignKeys)
        ->and(Schema::getForeignKeys('task_series'))->toBe($seriesForeignKeys)
        ->and(Schema::getIndexListing('task_series'))
        ->toContain('task_series_user_id_pet_id_index')
        ->and(Schema::getIndexListing('tasks'))
        ->not->toContain('tasks_user_id_pet_id_index');
});

it('preserves legacy guard artifacts and stops before retrying a partial migration', function () {
    $migration = taskOwnershipConstraintsMigration();
    $migration->down();

    Schema::create('task_series_ownership_guard_values', function (Blueprint $table): void {
        $table->unsignedTinyInteger('id')->primary();
    });

    $petIndexes = Schema::getIndexListing('pets');
    $taskSeriesIndexes = Schema::getIndexListing('task_series');
    $taskIndexes = Schema::getIndexListing('tasks');

    expect(fn () => $migration->up())
        ->toThrow(RuntimeException::class, 'partial or ambiguous state')
        ->and(Schema::hasTable('task_series_ownership_guard_values'))->toBeTrue()
        ->and(Schema::getIndexListing('pets'))->toBe($petIndexes)
        ->and(Schema::getIndexListing('task_series'))->toBe($taskSeriesIndexes)
        ->and(Schema::getIndexListing('tasks'))->toBe($taskIndexes);
});

it('aborts on a legacy ownership trigger without changing the schema', function () {
    if (DB::connection()->getDriverName() !== 'sqlite') {
        test()->markTestSkipped('The legacy trigger definition in this test uses SQLite syntax.');
    }

    $petIndexesBefore = Schema::getIndexListing('pets');
    $taskForeignKeysBefore = Schema::getForeignKeys('tasks');
    $seriesForeignKeysBefore = Schema::getForeignKeys('task_series');

    DB::unprepared(<<<'SQL'
        CREATE TRIGGER tasks_series_ownership_insert
        BEFORE INSERT ON tasks
        BEGIN
            SELECT 1;
        END
        SQL);

    expect(fn () => taskOwnershipConstraintsMigration()->up())
        ->toThrow(RuntimeException::class, 'partial or ambiguous state');

    expect(Schema::getIndexListing('pets'))->toBe($petIndexesBefore)
        ->and(Schema::getForeignKeys('tasks'))->toBe($taskForeignKeysBefore)
        ->and(Schema::getForeignKeys('task_series'))->toBe($seriesForeignKeysBefore);
});

it('aborts when unexpected ownership foreign keys are present', function () {
    $petIndexesBefore = Schema::getIndexListing('pets');
    $seriesForeignKeysBefore = Schema::getForeignKeys('task_series');

    Schema::table('tasks', function (Blueprint $table): void {
        $table->foreign('user_id', 'unexpected_tasks_user_owner_foreign')
            ->references('id')
            ->on('users')
            ->cascadeOnDelete();
    });

    expect(fn () => taskOwnershipConstraintsMigration()->up())
        ->toThrow(RuntimeException::class, 'partial or ambiguous state')
        ->and(Schema::getIndexListing('pets'))->toBe($petIndexesBefore)
        ->and(Schema::getForeignKeys('task_series'))->toBe($seriesForeignKeysBefore)
        ->and(collect(Schema::getForeignKeys('tasks'))
            ->filter(fn (array $foreignKey): bool => in_array('user_id', $foreignKey['columns'], true))
            ->count())->toBe(2);
});
