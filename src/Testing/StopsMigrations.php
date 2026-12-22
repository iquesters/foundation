<?php

namespace Iquesters\Foundation\Testing;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * For the modules' tests: a migration that converts data must be able to run again after it
 * stopped halfway (MySQL keeps every table change made until then).
 */
trait StopsMigrations
{
    /** A row as an older version left it: the given values, and something simple where the table needs one. */
    protected function oldRow(string $table, array $values): int
    {
        foreach (Schema::getColumns($table) as $column) {
            if (! array_key_exists($column['name'], $values) && ! $column['nullable'] && $column['default'] === null && ! $column['auto_increment']) {
                $values[$column['name']] = match (true) {
                    preg_match('/int|decimal|float|double/', $column['type_name']) === 1 => 1,
                    preg_match('/date|time/', $column['type_name']) === 1 => '2026-01-01 00:00:00',
                    $column['name'] === 'uid' => (string) Str::uuid7(),
                    default => substr(uniqid('x'), -12),
                };
            }
        }

        return Schema::withoutForeignKeyConstraints(fn () => DB::table($table)->insertGetId($values));
    }

    /** Runs up() or down(), stops it just before the first statement like $at, and runs it again to the end. */
    protected function stopAndRunAgain(object $migration, string $at, string $way = 'up'): void
    {
        $stop = true;
        DB::connection()->beforeExecuting(function (string $query) use (&$stop, $at) {
            if ($stop && preg_match($at, $query) === 1) {
                $stop = false;
                throw new RuntimeException('Stopped halfway');
            }
        });
        try {
            $migration->{$way}();
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'Stopped halfway') {
                throw $e;
            }
        }
        if ($stop) {
            throw new RuntimeException("The migration has no statement like {$at}");
        }
        $migration->{$way}();
    }
}
