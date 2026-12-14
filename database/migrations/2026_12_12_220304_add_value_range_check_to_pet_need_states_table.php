<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'pet_need_states';

    private const TEMPORARY_TABLE = 'pet_need_states_value_check_tmp';

    private const CHECK_CONSTRAINT_SUFFIX = '_value_range_check';

    private const UNIQUE_INDEX_COLUMNS = ['pet_id', 'need_key'];

    private const MAX_MYSQL_IDENTIFIER_LENGTH = 64;

    public function up(): void
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();

        if ($driver === 'mysql') {
            $this->assertExistingValuesAreValid($driver);
            $serverVersion = $connection->getServerVersion();

            if (
                ! preg_match('/^(\d+\.\d+\.\d+)/', $serverVersion, $versionMatch)
                || version_compare($versionMatch[1], '8.0.16', '<')
            ) {
                throw new RuntimeException(
                    "MySQL 8.0.16 or newer is required to enforce the pet need value check; got [{$serverVersion}].",
                );
            }

            $grammar = $connection->getSchemaGrammar();
            $connection->statement(sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s CHECK (%s BETWEEN 0 AND 100)',
                $grammar->wrapTable(self::TABLE),
                $grammar->wrap($this->checkConstraintName()),
                $grammar->wrap('value'),
            ));

            return;
        }

        if ($driver === 'sqlite') {
            $connection->transaction(function () use ($driver): void {
                $this->assertExistingValuesAreValid($driver);
                $this->rebuildSqliteTable(withValueCheck: true);
            });

            return;
        }

        throw new RuntimeException("The pet need value check is unsupported for database driver [{$driver}].");
    }

    public function down(): void
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();

        if ($driver === 'mysql') {
            $grammar = $connection->getSchemaGrammar();
            $connection->statement(sprintf(
                'ALTER TABLE %s DROP CHECK %s',
                $grammar->wrapTable(self::TABLE),
                $grammar->wrap($this->checkConstraintName()),
            ));

            return;
        }

        if ($driver === 'sqlite') {
            $connection->transaction(function (): void {
                $this->rebuildSqliteTable(withValueCheck: false);
            });

            return;
        }

        throw new RuntimeException("The pet need value check is unsupported for database driver [{$driver}].");
    }

    private function assertExistingValuesAreValid(string $driver): void
    {
        $query = DB::table(self::TABLE);

        $hasInvalidValues = $driver === 'sqlite'
            ? $query->whereRaw(
                'typeof("value") NOT IN (?, ?) OR "value" < ? OR "value" > ?',
                ['integer', 'real', 0, 100],
            )->exists()
            : $query->where(function ($query): void {
                $query->where('value', '<', 0)->orWhere('value', '>', 100);
            })->exists();

        if ($hasInvalidValues) {
            throw new RuntimeException('Cannot add the pet need value check while invalid values exist.');
        }
    }

    private function rebuildSqliteTable(bool $withValueCheck): void
    {
        $connection = DB::connection();
        $grammar = $connection->getSchemaGrammar();
        $wrap = fn (string $identifier): string => $grammar->wrap($identifier);

        Schema::dropIfExists(self::TEMPORARY_TABLE);
        $physicalTable = $connection->getTablePrefix().self::TABLE;
        $previousSequence = $this->sqliteSequenceFor($physicalTable);

        $definitions = [
            $wrap('id').' INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL',
            $wrap('pet_id').' INTEGER NOT NULL',
            $wrap('need_key')." VARCHAR CHECK ({$wrap('need_key')} IN ('hunger', 'thirst', 'happiness')) NOT NULL",
            $wrap('value').' NUMERIC NOT NULL',
            $wrap('anchored_at').' DATETIME NOT NULL',
            $wrap('is_frozen').' TINYINT(1) NOT NULL DEFAULT 0',
            $wrap('created_at').' DATETIME',
            $wrap('updated_at').' DATETIME',
            sprintf(
                'FOREIGN KEY (%s) REFERENCES %s (%s) ON DELETE CASCADE',
                $wrap('pet_id'),
                $grammar->wrapTable('pets'),
                $wrap('id'),
            ),
        ];

        if ($withValueCheck) {
            $definitions[] = sprintf(
                'CONSTRAINT %s CHECK (%s BETWEEN 0 AND 100)',
                $wrap($this->checkConstraintName()),
                $wrap('value'),
            );
        }

        $connection->statement(sprintf(
            'CREATE TABLE %s (%s)',
            $grammar->wrapTable(self::TEMPORARY_TABLE),
            implode(', ', $definitions),
        ));

        $columns = [
            'id',
            'pet_id',
            'need_key',
            'value',
            'anchored_at',
            'is_frozen',
            'created_at',
            'updated_at',
        ];

        $connection->table(self::TEMPORARY_TABLE)->insertUsing(
            $columns,
            $connection->table(self::TABLE)->select($columns),
        );

        Schema::drop(self::TABLE);
        Schema::rename(self::TEMPORARY_TABLE, self::TABLE);

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->unique(self::UNIQUE_INDEX_COLUMNS, $this->uniqueIndexName());
        });

        $this->preserveSqliteSequence(
            $physicalTable,
            $previousSequence,
            $this->sqliteSequenceFor($physicalTable),
        );
    }

    private function checkConstraintName(): string
    {
        $physicalTable = DB::connection()->getTablePrefix().self::TABLE;
        $name = $physicalTable.self::CHECK_CONSTRAINT_SUFFIX;

        if (strlen($name) <= self::MAX_MYSQL_IDENTIFIER_LENGTH) {
            return $name;
        }

        $suffix = '_'.substr(hash('sha256', $physicalTable), 0, 16).self::CHECK_CONSTRAINT_SUFFIX;
        $tablePrefixLength = self::MAX_MYSQL_IDENTIFIER_LENGTH - strlen($suffix);

        return substr($physicalTable, 0, $tablePrefixLength).$suffix;
    }

    private function uniqueIndexName(): string
    {
        $connection = DB::connection();
        $table = self::TABLE;

        if ($connection->getConfig('prefix_indexes')) {
            $table = $connection->getTablePrefix().$table;
        }

        return str_replace(
            ['-', '.'],
            '_',
            strtolower($table.'_'.implode('_', self::UNIQUE_INDEX_COLUMNS).'_unique'),
        );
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
};
