<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$originalDatabaseConfig = null;
$originalDefaultConnection = null;

beforeEach(function () use (&$originalDatabaseConfig, &$originalDefaultConnection): void {
    $originalDatabaseConfig = config('database.connections.sqlite');
    $originalDefaultConnection = config('database.default');

    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => ':memory:',
        'database.connections.sqlite.prefix' => '',
        'database.connections.sqlite.prefix_indexes' => false,
    ]);

    DB::purge('sqlite');
});

afterEach(function () use (&$originalDatabaseConfig, &$originalDefaultConnection): void {
    DB::purge('sqlite');

    config([
        'database.default' => $originalDefaultConnection,
        'database.connections.sqlite' => $originalDatabaseConfig,
    ]);
});

it('rolls back the complete SQLite rebuild when a statement fails after dropping the original table', function () {
    $connection = configurePetNeedMigrationDatabase();
    createPetNeedMigrationSchema();
    Schema::create('pet_need_states_value_check_tmp', function (Blueprint $table): void {
        $table->string('marker');
    });
    DB::table('pet_need_states_value_check_tmp')->insert(['marker' => 'preexisting']);

    $shouldFail = true;
    DB::listen(function (QueryExecuted $query) use (&$shouldFail): void {
        $normalizedSql = strtolower(str_replace(['"', '`'], '', trim($query->sql)));

        if ($shouldFail && $normalizedSql === 'drop table pet_need_states') {
            $shouldFail = false;
            throw new RuntimeException('Simulated failure after dropping the original table.');
        }
    });

    expect(fn () => runPetNeedValueCheckMigration('up'))
        ->toThrow(RuntimeException::class, 'Simulated failure after dropping the original table.');

    expect(Schema::hasTable('pet_need_states'))->toBeTrue()
        ->and(Schema::hasTable('pet_need_states_value_check_tmp'))->toBeTrue()
        ->and(DB::table('pet_need_states_value_check_tmp')->value('marker'))->toBe('preexisting')
        ->and((float) DB::table('pet_need_states')->where('id', 4)->value('value'))->toBe(42.5)
        ->and(sqliteUniqueIndexNames($connection, 'pet_need_states'))
        ->toContain('pet_need_states_pet_id_need_key_unique');
});

it('preserves the historical SQLite autoincrement sequence and Laravel index name through up and down', function () {
    $connection = configurePetNeedMigrationDatabase('tenant_', true);
    createPetNeedMigrationSchema();

    expect(sqliteSequenceFor('tenant_pet_need_states'))->toBe(9);

    $migration = petNeedValueCheckMigration();
    $migration->up();

    expect(sqliteSequenceFor('tenant_pet_need_states'))->toBe(9)
        ->and(Schema::hasTable('pet_need_states_value_check_tmp'))->toBeFalse()
        ->and(sqliteUniqueIndexNames($connection, 'tenant_pet_need_states'))
        ->toContain('tenant_pet_need_states_pet_id_need_key_unique');

    $tableDefinition = sqliteTableDefinition('tenant_pet_need_states');
    expect($tableDefinition)->toContain('BETWEEN 0 AND 100');

    $migration->down();

    expect(sqliteSequenceFor('tenant_pet_need_states'))->toBe(9)
        ->and(sqliteUniqueIndexNames($connection, 'tenant_pet_need_states'))
        ->toContain('tenant_pet_need_states_pet_id_need_key_unique')
        ->and(sqliteTableDefinition('tenant_pet_need_states'))->not->toContain('BETWEEN 0 AND 100');

    $petId = DB::table('pets')->value('id');
    $nextId = DB::table('pet_need_states')->insertGetId([
        'pet_id' => $petId,
        'need_key' => 'thirst',
        'value' => '80.00',
        'anchored_at' => '2026-12-12 08:00:00',
    ]);

    expect($nextId)->toBe(10);
});

it('preserves state data and relational structure through successful rebuild and rollback', function () {
    $connection = configurePetNeedMigrationDatabase();
    createPetNeedMigrationSchema();

    $before = petNeedMigrationStateSnapshot();
    $petId = (int) DB::table('pets')->value('id');
    $migration = petNeedValueCheckMigration();

    $migration->up();

    expect(petNeedMigrationStateSnapshot())->toBe($before)
        ->and(Schema::hasTable('pet_need_states_value_check_tmp'))->toBeFalse()
        ->and(sqliteTableDefinition('pet_need_states'))->toContain('BETWEEN 0 AND 100');

    assertPetNeedMigrationRelationalStructure($connection);
    assertPetNeedMigrationConstraintsRejectInvalidRows($petId);

    $migration->down();

    expect(petNeedMigrationStateSnapshot())->toBe($before)
        ->and(Schema::hasTable('pet_need_states'))->toBeTrue()
        ->and(Schema::hasTable('pet_need_states_value_check_tmp'))->toBeFalse()
        ->and(Schema::hasColumns('pet_need_states', [
            'id',
            'pet_id',
            'need_key',
            'value',
            'anchored_at',
            'is_frozen',
            'created_at',
            'updated_at',
        ]))
        ->and(sqliteTableDefinition('pet_need_states'))->not->toContain('BETWEEN 0 AND 100');

    assertPetNeedMigrationRelationalStructure($connection);
    assertPetNeedMigrationConstraintsRejectInvalidRows($petId);
});

it('matches Laravel index naming when prefix_indexes is disabled', function () {
    $connection = configurePetNeedMigrationDatabase('tenant_', false);
    createPetNeedMigrationSchema();

    runPetNeedValueCheckMigration('up');

    expect(sqliteUniqueIndexNames($connection, 'tenant_pet_need_states'))
        ->toContain('pet_need_states_pet_id_need_key_unique');
});

it('generates distinct bounded check names for long prefixed table names', function () {
    $sharedPrefix = str_repeat('tenant_segment_', 4);
    $firstPrefix = $sharedPrefix.'north_';
    $secondPrefix = $sharedPrefix.'south_';
    $connection = configurePetNeedMigrationDatabase($firstPrefix, true);
    createPetNeedMigrationSchema();

    runPetNeedValueCheckMigration('up');

    $firstTableDefinition = sqliteTableDefinition($firstPrefix.'pet_need_states');
    preg_match('/CONSTRAINT "([^"]+)" CHECK/', $firstTableDefinition, $firstMatches);

    $connection->setTablePrefix($secondPrefix);
    createPetNeedMigrationSchema();
    runPetNeedValueCheckMigration('up');

    $secondTableDefinition = sqliteTableDefinition($secondPrefix.'pet_need_states');
    preg_match('/CONSTRAINT "([^"]+)" CHECK/', $secondTableDefinition, $secondMatches);

    expect($firstMatches)->toHaveKey(1)
        ->and($secondMatches)->toHaveKey(1)
        ->and($firstMatches[1])->not->toBe($secondMatches[1])
        ->and(strlen($firstMatches[1]))->toBeLessThanOrEqual(64)
        ->and(strlen($secondMatches[1]))->toBeLessThanOrEqual(64)
        ->and($firstMatches[1])->toMatch('/_[a-f0-9]{16}_value_range_check$/')
        ->and($secondMatches[1])->toMatch('/_[a-f0-9]{16}_value_range_check$/')
        ->and($firstTableDefinition)->toContain('BETWEEN 0 AND 100')
        ->and($secondTableDefinition)->toContain('BETWEEN 0 AND 100');
});

function configurePetNeedMigrationDatabase(string $prefix = '', bool $prefixIndexes = false): Connection
{
    config([
        'database.connections.sqlite.prefix' => $prefix,
        'database.connections.sqlite.prefix_indexes' => $prefixIndexes,
    ]);

    DB::purge('sqlite');

    return DB::connection('sqlite');
}

function createPetNeedMigrationSchema(): void
{
    Schema::create('pets', function (Blueprint $table): void {
        $table->id();
    });

    Schema::create('pet_need_states', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('pet_id')->constrained('pets')->cascadeOnDelete();
        $table->enum('need_key', ['hunger', 'thirst', 'happiness']);
        $table->decimal('value', 5, 2);
        $table->dateTime('anchored_at');
        $table->boolean('is_frozen')->default(false);
        $table->timestamps();
        $table->unique(['pet_id', 'need_key']);
    });

    $petId = DB::table('pets')->insertGetId([]);

    DB::table('pet_need_states')->insert([
        'id' => 4,
        'pet_id' => $petId,
        'need_key' => 'hunger',
        'value' => '42.50',
        'anchored_at' => '2026-12-12 08:00:00',
        'is_frozen' => false,
        'created_at' => '2026-12-12 08:00:00',
        'updated_at' => '2026-12-12 08:00:00',
    ]);

    DB::table('pet_need_states')->insert([
        'id' => 9,
        'pet_id' => $petId,
        'need_key' => 'thirst',
        'value' => '80.00',
        'anchored_at' => '2026-12-12 08:00:00',
        'is_frozen' => false,
        'created_at' => '2026-12-12 08:00:00',
        'updated_at' => '2026-12-12 08:00:00',
    ]);

    DB::table('pet_need_states')->where('id', 9)->delete();
}

function petNeedValueCheckMigration(): Migration
{
    return require database_path(
        'migrations/2026_12_12_220304_add_value_range_check_to_pet_need_states_table.php',
    );
}

function runPetNeedValueCheckMigration(string $method): void
{
    petNeedValueCheckMigration()->{$method}();
}

function sqliteSequenceFor(string $physicalTable): ?int
{
    $sequence = DB::selectOne(
        'SELECT seq FROM sqlite_sequence WHERE name = ?',
        [$physicalTable],
    );

    return $sequence === null ? null : (int) $sequence->seq;
}

/**
 * @return list<string>
 */
function sqliteUniqueIndexNames(Connection $connection, string $physicalTable): array
{
    $indexes = $connection->select(sprintf('PRAGMA index_list("%s")', $physicalTable));

    return array_values(array_map(
        static fn (object $index): string => $index->name,
        array_filter($indexes, static fn (object $index): bool => (int) $index->unique === 1),
    ));
}

function sqliteTableDefinition(string $physicalTable): string
{
    $table = DB::selectOne(
        'SELECT sql FROM sqlite_master WHERE type = ? AND name = ?',
        ['table', $physicalTable],
    );

    return (string) $table->sql;
}

/**
 * @return list<array{
 *     id: int,
 *     pet_id: int,
 *     need_key: string,
 *     value: string,
 *     anchored_at: string,
 *     is_frozen: int,
 *     created_at: string,
 *     updated_at: string
 * }>
 */
function petNeedMigrationStateSnapshot(): array
{
    return DB::table('pet_need_states')
        ->select([
            'id',
            'pet_id',
            'need_key',
            'anchored_at',
            'is_frozen',
            'created_at',
            'updated_at',
        ])
        ->selectRaw('CAST("value" AS TEXT) AS value')
        ->orderBy('id')
        ->get()
        ->map(static fn (object $state): array => [
            'id' => (int) $state->id,
            'pet_id' => (int) $state->pet_id,
            'need_key' => (string) $state->need_key,
            'value' => normalizePetNeedMigrationDecimal((string) $state->value),
            'anchored_at' => (string) $state->anchored_at,
            'is_frozen' => (int) $state->is_frozen,
            'created_at' => (string) $state->created_at,
            'updated_at' => (string) $state->updated_at,
        ])
        ->all();
}

function normalizePetNeedMigrationDecimal(string $value): string
{
    if (! preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $value, $matches)) {
        throw new RuntimeException("Unexpected SQLite decimal value [{$value}].");
    }

    $integer = ltrim($matches[2], '0') ?: '0';
    $fraction = str_pad(substr($matches[3] ?? '', 0, 2), 2, '0');
    $sign = $matches[1] === '-' && ($integer !== '0' || $fraction !== '00') ? '-' : '';

    return $sign.$integer.'.'.$fraction;
}

function assertPetNeedMigrationRelationalStructure(Connection $connection): void
{
    $foreignKeys = $connection->select('PRAGMA foreign_key_list("pet_need_states")');
    $uniqueIndexName = 'pet_need_states_pet_id_need_key_unique';

    expect((int) $connection->selectOne('PRAGMA foreign_keys')->foreign_keys)->toBe(1)
        ->and(collect($foreignKeys)->contains(
            static fn (object $foreignKey): bool => $foreignKey->table === 'pets'
                && $foreignKey->from === 'pet_id'
                && $foreignKey->to === 'id'
                && strtolower($foreignKey->on_delete) === 'cascade',
        ))->toBeTrue()
        ->and($connection->select('PRAGMA foreign_key_check'))->toBe([])
        ->and(sqliteUniqueIndexNames($connection, 'pet_need_states'))->toContain($uniqueIndexName)
        ->and(sqliteUniqueIndexColumns($connection, $uniqueIndexName))->toBe(['pet_id', 'need_key']);
}

function assertPetNeedMigrationConstraintsRejectInvalidRows(int $petId): void
{
    $attributes = [
        'pet_id' => $petId,
        'value' => '25.00',
        'anchored_at' => '2026-12-12 08:00:00',
        'is_frozen' => false,
        'created_at' => '2026-12-12 08:00:00',
        'updated_at' => '2026-12-12 08:00:00',
    ];

    expect(fn () => DB::table('pet_need_states')->insert($attributes + ['need_key' => 'invalid']))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::table('pet_need_states')->insert($attributes + ['need_key' => 'hunger']))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::table('pet_need_states')->insert([
            ...$attributes,
            'pet_id' => 0,
            'need_key' => 'happiness',
        ]))->toThrow(QueryException::class);
}

/**
 * @return list<string>
 */
function sqliteUniqueIndexColumns(Connection $connection, string $indexName): array
{
    $quotedIndexName = str_replace('"', '""', $indexName);
    $columns = $connection->select(sprintf('PRAGMA index_info("%s")', $quotedIndexName));

    return array_values(array_map(
        static fn (object $column): string => $column->name,
        $columns,
    ));
}
