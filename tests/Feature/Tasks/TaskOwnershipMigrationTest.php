<?php

use Illuminate\Database\Migrations\Migration;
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

it('uses composite constraints instead of ownership triggers', function () {
    $foreignKeys = collect(Schema::getForeignKeys('tasks'))
        ->filter(static fn (array $foreignKey): bool => $foreignKey['columns'] === [
            'task_series_user_id',
            'task_series_pet_id',
            'task_series_id',
        ]);
    $taskDefinition = DB::table('sqlite_master')
        ->where('type', 'table')
        ->where('name', 'tasks')
        ->value('sql');
    $ownershipTriggers = DB::table('sqlite_master')
        ->where('type', 'trigger')
        ->whereIn('name', [
            'tasks_series_ownership_insert',
            'tasks_series_ownership_update',
            'task_series_tasks_ownership_update',
        ])
        ->pluck('name');

    expect(Schema::hasColumns('tasks', [
        'task_series_user_id',
        'task_series_pet_id',
        'task_series_ownership_guard',
    ]))->toBeTrue()
        ->and($foreignKeys)->toHaveCount(1)
        ->and($foreignKeys->first()['foreign_table'])->toBe('task_series')
        ->and($foreignKeys->first()['foreign_columns'])->toBe(['user_id', 'pet_id', 'id'])
        ->and(strtolower($foreignKeys->first()['on_delete']))->toBe('set null')
        ->and($taskDefinition)->toContain('tasks_series_ownership_check')
        ->and($ownershipTriggers)->toBeEmpty();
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
        ->not->toContain('tasks_user_id_pet_id_index');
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

it('aborts on a legacy ownership trigger without changing the schema', function () {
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
