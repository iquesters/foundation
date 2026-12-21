<?php

namespace Iquesters\Foundation\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Support\Uid;

/**
 * The move from ULIDs to UUIDv7 (see Support\Uid), for each module's upgrade migration.
 * Nothing is lost and every step can run again:
 *
 *  - tables(): each table's `uid` becomes `char(36)`; every old ULID in it becomes its UUIDv7
 *    and the old value is kept in a new `legacy_uid` column (so it can be undone).
 *  - references(): a column that holds another table's uid (e.g. `table_schema_uid`).
 *  - jsonKeys(): uids saved as values in JSON (`"registration":"01…"`), changed in the text
 *    only, so the rest of the JSON stays exactly as it was.
 *  - restore(): down(): the old ULIDs back from `legacy_uid` (rows made since keep theirs).
 *  - restoreReferences() / restoreJsonKeys(): down(): what references() / jsonKeys() changed,
 *    back to the old ULIDs, using the converted tables' `legacy_uid`. Call them BEFORE
 *    restore(), while those tables still hold both values.
 *
 * Only values that are ULIDs are changed: a slug, a path or anything else is left as it is.
 * Rows are linked by their numeric `id`, so no foreign key changes.
 */
final class UidUpgrade
{
    private const CHUNK = 500;

    /** @param array<int, string> $tables */
    public static function tables(array $tables, string $column = 'uid'): void
    {
        foreach ($tables as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }
            self::widen($table, $column);
            if (! Schema::hasColumn($table, 'legacy_uid')) {
                Schema::table($table, function (Blueprint $blueprint) use ($column) {
                    $blueprint->char('legacy_uid', Uid::LEGACY_LENGTH)->nullable()->after($column)->index();
                });
            }
            self::convert($table, $column, true);
        }
    }

    /**
     * A column holding another table's uid: widened when too narrow, its ULIDs converted.
     * $where narrows the rows, e.g. a meta table's ['meta_key' => ['form_schema_uid', …]]
     * (a list is "one of").
     *
     * @param  array<string, mixed>  $where
     */
    public static function references(string $table, string $column, array $where = []): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }
        self::widen($table, $column);
        self::convert($table, $column, false, $where);
    }

    /**
     * Uids saved under these keys in a JSON (or JSON-like text) column, anywhere in it:
     * `"key":"01…"` → `"key":"019…-…"`. $where narrows the rows (e.g. ['module' => '…']).
     *
     * @param  array<int, string>  $keys
     * @param  array<string, mixed>  $where
     */
    public static function jsonKeys(string $table, string $column, array $keys, array $where = []): void
    {
        if ($keys === [] || ! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }
        $pattern = '/("(?:'.implode('|', array_map(fn ($k) => preg_quote($k, '/'), $keys)).')"\s*:\s*")([0-7][0-9A-HJKMNP-TV-Z]{25})(")/i';
        $key = Schema::hasColumn($table, 'id') ? 'id' : null;

        $query = DB::table($table)->where($where)->whereNotNull($column)->where(function ($q) use ($column, $keys) {
            foreach ($keys as $k) {
                $q->orWhere($column, 'like', '%"'.$k.'"%');
            }
        });
        $update = function ($row) use ($table, $column, $pattern, $key) {
            $text = (string) $row->{$column};
            $new = preg_replace_callback($pattern, fn ($m) => $m[1].Uid::fromLegacy($m[2]).$m[3], $text);
            if ($new !== null && $new !== $text) {
                $match = $key ? [$key => $row->{$key}] : [$column => $text];
                DB::table($table)->where($match)->update([$column => $new]);
            }
        };
        $key ? $query->chunkById(self::CHUNK, fn ($rows) => $rows->each($update), $key) : $query->get()->each($update);
    }

    /**
     * down(), before restore(): a column that references() converted gets the old ULIDs back,
     * from the tables it points to ($sources: their uid → legacy_uid). A uid made since the
     * upgrade (no legacy_uid) stays as it is.
     *
     * @param  array<int, string>  $sources
     * @param  array<string, mixed>  $where
     */
    public static function restoreReferences(string $table, string $column, array $sources, array $where = []): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }
        foreach (array_chunk(self::legacyMap($sources), self::CHUNK, true) as $map) {
            foreach ($map as $uid => $legacy) {
                $query = DB::table($table)->where($column, $uid);
                foreach ($where as $name => $value) {
                    is_array($value) ? $query->whereIn($name, $value) : $query->where($name, $value);
                }
                $query->update([$column => $legacy]);
            }
        }
    }

    /**
     * down(), before restore(): the uids jsonKeys() changed under these keys, back to the old
     * ULIDs (from $sources' uid → legacy_uid), in the text only.
     *
     * @param  array<int, string>  $keys
     * @param  array<int, string>  $sources
     * @param  array<string, mixed>  $where
     */
    public static function restoreJsonKeys(string $table, string $column, array $keys, array $sources, array $where = []): void
    {
        if ($keys === [] || ! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }
        $map = self::legacyMap($sources);
        if ($map === []) {
            return;
        }
        $pattern = '/("(?:'.implode('|', array_map(fn ($k) => preg_quote($k, '/'), $keys)).')"\s*:\s*")([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})(")/i';
        $key = Schema::hasColumn($table, 'id') ? 'id' : null;

        $query = DB::table($table)->where($where)->whereNotNull($column)->where(function ($q) use ($column, $keys) {
            foreach ($keys as $k) {
                $q->orWhere($column, 'like', '%"'.$k.'"%');
            }
        });
        $update = function ($row) use ($table, $column, $pattern, $key, $map) {
            $text = (string) $row->{$column};
            $new = preg_replace_callback($pattern, fn ($m) => $m[1].($map[strtolower($m[2])] ?? $m[2]).$m[3], $text);
            if ($new !== null && $new !== $text) {
                $match = $key ? [$key => $row->{$key}] : [$column => $text];
                DB::table($table)->where($match)->update([$column => $new]);
            }
        };
        $key ? $query->chunkById(self::CHUNK, fn ($rows) => $rows->each($update), $key) : $query->get()->each($update);
    }

    /**
     * uid → its old ULID, for every converted row of these tables.
     *
     * @param  array<int, string>  $tables
     * @return array<string, string>
     */
    private static function legacyMap(array $tables): array
    {
        $map = [];
        foreach ($tables as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'legacy_uid')) {
                // The uid each old ULID became, by the fixed rule: the same whether that table
                // still holds it or was rolled back first (its uid a ULID again).
                foreach (DB::table($table)->whereNotNull('legacy_uid')->pluck('legacy_uid') as $legacy) {
                    if (Uid::isLegacy($legacy)) {
                        $map[Uid::fromLegacy((string) $legacy)] = (string) $legacy;
                    }
                }
            }
        }

        return $map;
    }

    /** down(): the old ULIDs back from `legacy_uid`. Rows made since keep their UUIDs. */
    public static function restore(array $tables, string $column = 'uid'): void
    {
        foreach ($tables as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'legacy_uid')) {
                DB::table($table)->whereNotNull('legacy_uid')->update([$column => DB::raw('legacy_uid')]);
            }
        }
    }

    /** Make room for a UUID (36 characters), keeping the column's index and whether it may be empty. */
    private static function widen(string $table, string $column): void
    {
        $info = collect(Schema::getColumns($table))->firstWhere('name', $column);
        if (! $info) {
            return;
        }
        $type = strtolower((string) ($info['type'] ?? ''));
        if (preg_match('/\((\d+)\)/', $type, $m) && (int) $m[1] >= Uid::LENGTH) {
            return;
        }
        if (preg_match('/text|json|blob/', $type)) {
            return;
        }
        $nullable = (bool) ($info['nullable'] ?? false);
        Schema::table($table, function (Blueprint $blueprint) use ($column, $nullable, $type) {
            $definition = str_starts_with($type, 'varchar')
                ? $blueprint->string($column, Uid::LENGTH)
                : $blueprint->char($column, Uid::LENGTH);
            $definition->nullable($nullable)->change();
        });
    }

    /** Every old ULID in the column becomes its UUIDv7 (kept in legacy_uid when $keep). */
    private static function convert(string $table, string $column, bool $keep, array $where = []): void
    {
        $key = Schema::hasColumn($table, 'id') ? 'id' : $column;
        $query = DB::table($table);
        foreach ($where as $name => $value) {
            is_array($value) ? $query->whereIn($name, $value) : $query->where($name, $value);
        }
        $query
            ->whereRaw('LENGTH('.DB::getQueryGrammar()->wrap($column).') = ?', [Uid::LEGACY_LENGTH])
            ->select(array_unique([$key, $column]))
            ->chunkById(self::CHUNK, function ($rows) use ($table, $column, $keep, $key) {
                // One UPDATE per chunk (a big log table converts in seconds, not minutes).
                $legacy = $new = $keys = [];
                foreach ($rows as $row) {
                    $old = (string) $row->{$column};
                    if (Uid::isLegacy($old)) {
                        $keys[] = $row->{$key};
                        $legacy[] = [$row->{$key}, strtoupper($old)];
                        $new[] = [$row->{$key}, Uid::fromLegacy($old)];
                    }
                }
                if ($keys === []) {
                    return;
                }
                $grammar = DB::getQueryGrammar();
                $case = fn (array $pairs) => 'CASE '.$grammar->wrap($key).str_repeat(' WHEN ? THEN ?', count($pairs)).' END';
                // legacy_uid first: MySQL sets columns left to right, and the CASE may read the uid.
                $sets = $keep ? [$grammar->wrap('legacy_uid').' = '.$case($legacy)] : [];
                $sets[] = $grammar->wrap($column).' = '.$case($new);
                $bindings = array_merge($keep ? array_merge(...$legacy) : [], array_merge(...$new), $keys);
                DB::update(
                    'UPDATE '.$grammar->wrapTable($table).' SET '.implode(', ', $sets)
                    .' WHERE '.$grammar->wrap($key).' IN ('.implode(', ', array_fill(0, count($keys), '?')).')',
                    $bindings
                );
            }, $key);
    }
}
