<?php

namespace Iquesters\Foundation\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Helpers for migrations that tighten existing module tables in place.
 * Every method is idempotent, so it is safe on fresh and existing installs.
 */
final class SchemaHardening
{
    use Loggable;

    /**
     * Remove duplicate (ref_parent, meta_key) rows, keeping the newest, then
     * add a unique index (which also serves meta lookups).
     */
    public static function uniqueMetaKeys(string $table): void
    {
        if (! Schema::hasTable($table) || self::hasIndex($table, "{$table}_ref_parent_meta_key_unique")) {
            return;
        }

        // Keep the newest id per (ref_parent, meta_key); GROUP BY treats NULL parents as one group.
        // Portable SQL (MySQL, PostgreSQL, SQLite); the derived table lets MySQL read the table it deletes from.
        $keep = DB::query()->fromSub(
            DB::table($table)->selectRaw('MAX(id) AS id')->groupBy('ref_parent', 'meta_key'),
            'keep'
        )->select('id');

        $removed = DB::table($table)->whereNotIn('id', $keep)->delete();

        Schema::table($table, function (Blueprint $t) {
            $t->unique(['ref_parent', 'meta_key']);
        });

        self::logInfo("Unique (ref_parent, meta_key) added to {$table}", ['duplicate_rows_removed' => $removed]);
    }

    /** Widen a column to LONGTEXT (values over 255 chars were being truncated). */
    /**
     * Adds the columns of $define the table doesn't have yet: a migration that stopped halfway can
     * run again. Columns only; an index in a step of its own (Schema::hasIndex).
     */
    public static function addColumns(string $table, \Closure $define): void
    {
        $have = Schema::getColumnListing($table);
        Schema::table($table, function (Blueprint $t) use ($define, $have) {
            $define($t);
            foreach ($t->getColumns() as $column) {
                if (in_array($column->get('name'), $have, true)) {
                    $t->removeColumn($column->get('name'));
                }
            }
        });
    }

    public static function longText(string $table, string $column, bool $nullable = false): void
    {
        if (! Schema::hasColumn($table, $column)) {
            return;
        }

        Schema::table($table, function (Blueprint $t) use ($column, $nullable) {
            $col = $t->longText($column);
            $nullable ? $col->nullable()->change() : $col->change();
        });
    }

    /**
     * created_by / updated_by as every module keeps them (Support\Author): a user's id, 0 for the
     * system, empty for "not recorded". No foreign key (there is no user 0) and no default.
     * Empty ones (they meant the system before) and ids of users that no longer exist become 0.
     */
    public static function authors(string $table): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }
        $columns = array_values(array_filter(['created_by', 'updated_by'], fn ($column) => Schema::hasColumn($table, $column)));
        self::dropAuditForeignKeys($table);
        $definitions = collect(Schema::getColumns($table))->keyBy('name');
        $change = array_filter($columns, fn ($column) => ! $definitions[$column]['nullable']
            || ! in_array($definitions[$column]['default'], [null, 'NULL'], true)
            || ! str_contains((string) $definitions[$column]['type'], 'unsigned'));
        if ($change) {
            Schema::table($table, function (Blueprint $t) use ($change) {
                foreach ($change as $column) {
                    $t->unsignedBigInteger($column)->nullable()->default(null)->change();
                }
            });
        }

        $users = Schema::hasTable('users');
        foreach ($columns as $column) {
            $rows = DB::table($table)->where(fn ($q) => $q->whereNull($column)
                ->when($users, fn ($q) => $q->orWhere(fn ($q) => $q->where($column, '<>', 0)->whereNotIn($column, DB::table('users')->select('id')))))
                ->update([$column => 0]);
            if ($rows > 0) {
                self::logInfo("{$table}.{$column}: the system (0) where nobody was named", ['rows' => $rows]);
            }
        }
    }

    /** Reverse of authors(): empty for the system again, which the older code reads as "System". */
    public static function authorsBack(string $table): void
    {
        foreach (['created_by', 'updated_by'] as $column) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                DB::table($table)->where($column, 0)->update([$column => null]);
            }
        }
    }

    /** The name the first migrations call it by; there are no foreign keys any more. */
    public static function auditForeignKeys(string $table): void
    {
        self::authors($table);
    }

    /**
     * Drops the foreign keys these columns had to users (the columns stay as they are; an empty
     * deleted_by means "not deleted", so authors() leaves it empty).
     */
    public static function dropAuditForeignKeys(string $table): void
    {
        foreach (['created_by', 'updated_by', 'deleted_by'] as $column) {
            if (Schema::hasTable($table) && self::hasForeignKey($table, "{$table}_{$column}_foreign")) {
                Schema::table($table, fn (Blueprint $t) => $t->dropForeign([$column]));
            }
        }
    }

    public static function dropUniqueMetaKeys(string $table): void
    {
        if (Schema::hasTable($table) && self::hasIndex($table, "{$table}_ref_parent_meta_key_unique")) {
            Schema::table($table, fn (Blueprint $t) => $t->dropUnique(['ref_parent', 'meta_key']));
        }
    }

    private static function hasIndex(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn ($index) => $index['name'] === $name);
    }

    private static function hasForeignKey(string $table, string $name): bool
    {
        return collect(Schema::getForeignKeys($table))->contains(fn ($fk) => $fk['name'] === $name);
    }
}
