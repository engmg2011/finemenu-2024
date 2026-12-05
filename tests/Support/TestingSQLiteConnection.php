<?php

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\Grammar;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Fluent;

/**
 * Lets the real (MySQL-oriented) migrations run on SQLite in tests.
 *
 * SQLite can't drop foreign keys or change column types without rebuilding the table, and
 * Laravel 10 refuses such migrations. See the blueprint below for what is relaxed and why.
 * Only registered by tests (Tests\Concerns\UsesRealSchema); production never sees it.
 */
class TestingSQLiteConnection extends SQLiteConnection
{
    public static function register(): void
    {
        Connection::resolverFor('sqlite', fn($pdo, $database, $prefix, $config)
            => new self($pdo, $database, $prefix, $config));
    }

    /**
     * MySQL-only statements in migrations, skipped on the (empty) test database:
     *  - ALTER TABLE ... MODIFY: only changes a column type, which SQLite ignores;
     *  - UPDATE t alias JOIN ...: data backfills, nothing to backfill in a fresh database.
     */
    public function statement($query, $bindings = [])
    {
        if (preg_match('/^\s*ALTER\s+TABLE\s+\S+\s+MODIFY\s/i', $query)
            || preg_match('/^\s*UPDATE\s+\S+\s+\w+\s+JOIN\s/i', $query)) {
            return true;
        }
        return parent::statement($query, $bindings);
    }

    public function getSchemaBuilder()
    {
        $builder = parent::getSchemaBuilder();
        $builder->blueprintResolver(fn($table, $callback, $prefix)
            => new class($table, $callback, $prefix) extends Blueprint {
                // SQLite can't drop foreign keys; tests don't need them
                public function dropForeign($index)
                {
                    return new Fluent();
                }

                // Plain string instead of a CHECK constraint, so later enum value changes apply
                public function enum($column, array $allowed)
                {
                    return $this->string($column);
                }

                // ->change() needs doctrine/dbal on SQLite. The real migrations only widen
                // `type` columns (enum -> string, same nullability/defaults), which a plain
                // string column already covers, so changed columns are skipped.
                public function build(Connection $connection, Grammar $grammar)
                {
                    $this->columns = array_values(array_filter($this->columns, fn($column) => !$column->change));
                    parent::build($connection, $grammar);
                }
            });
        return $builder;
    }
}
