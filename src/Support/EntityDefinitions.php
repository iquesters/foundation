<?php

namespace Iquesters\Foundation\Support;

use ArrayObject;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the entity definitions say about a table, for code that works with any table (the
 * activity log, one person's data, the entity API). A module says it once, in the
 * $entities of its seeder (BaseSeeder):
 *
 *   'event_registrations' => [
 *       'fields' => [],                              // filled from the table's columns
 *       'personal' => ['name', 'email', 'phone'],    // about a person: masked in logs, in their export
 *       'person' => 'user_id',                       // whose record it is
 *       'parent' => ['events', 'event_id'],          // it belongs to this record
 *       'api_writes' => false,                       // the generic entity API may only read it
 *   ]
 *
 * Read once per request. A table without a definition has no answers (empty, null, true).
 */
final class EntityDefinitions
{
    private const KEPT = 'foundation.entity_definitions';

    /** @return array<int, string> the columns and added fields that say something about a person */
    public static function personal(string $table): array
    {
        return self::of($table)['personal'] ?? [];
    }

    /** May the generic entity API (and a business entity) write to this table? */
    public static function writable(string $table): bool
    {
        return self::of($table)['api_writes'] ?? true;
    }

    /** Is the value of the type the definition gives this added field? Unknown keys and empty values: yes. */
    public static function metaFits(string $table, string $key, mixed $value): bool
    {
        $type = self::of($table)['metas'][$key] ?? null;
        if ($type === null || $value === null || $value === '') {
            return true;
        }

        return match ($type) {
            'integer', 'int', 'bigint', 'number', 'decimal', 'float' => is_numeric($value),
            'boolean', 'bool', 'tinyint' => in_array((string) $value, ['0', '1'], true),
            'date', 'datetime', 'timestamp' => strtotime((string) $value) !== false,
            'json' => json_decode((string) $value) !== null || trim((string) $value) === 'null',
            default => is_scalar($value),
        };
    }

    /** @return array{table: string, label: string, personal: array<int, string>, person: ?string, parent_table: ?string, parent_column: ?string, api_writes: bool, metas: array<string, string>, labels: array<string, string>}|null */
    public static function of(string $table): ?array
    {
        return self::all()[$table] ?? null;
    }

    /** @return array<string, array<string, mixed>> table => its definition */
    public static function all(): array
    {
        $app = app();
        $app->scopedIf(self::KEPT, fn () => new ArrayObject);
        $kept = $app->make(self::KEPT);

        return $kept['all'] ??= self::load();
    }

    /** Read them again (a definition was saved). */
    public static function forget(): void
    {
        app()->forgetInstance(self::KEPT);
    }

    private static function load(): array
    {
        try {
            if (! Schema::hasColumn('entities', 'table_name')) {
                return []; // Before foundation's migration.
            }
            $rows = DB::table('entities')->whereNotNull('table_name')->where('status', '!=', 'deleted')
                ->get(['entity_name', 'table_name', 'fields', 'meta_fields', 'person_column', 'parent_table', 'parent_column', 'api_writes']);
        } catch (\Throwable) {
            return []; // No database yet.
        }

        $all = [];
        foreach ($rows as $row) {
            $fields = json_decode((string) $row->fields, true) ?: [];
            $metas = json_decode((string) $row->meta_fields, true) ?: [];
            $personal = $labels = $types = [];
            foreach ($fields as $name => $field) {
                $name = is_array($field) ? ($field['name'] ?? $name) : $name;
                $labels[$name] = is_array($field) ? ($field['label'] ?? $name) : $name;
                if (is_array($field) && ! empty($field['personal'])) {
                    $personal[] = $name;
                }
            }
            foreach ($metas as $field) {
                if (is_array($field) && ! empty($field['meta_key'])) {
                    $types[$field['meta_key']] = strtolower((string) ($field['type'] ?? 'text'));
                    if (! empty($field['personal'])) {
                        $personal[] = $field['meta_key'];
                    }
                }
            }
            $all[$row->table_name] = [
                'table' => $row->table_name,
                'label' => ucfirst(str_replace(['_', '-'], ' ', $row->entity_name)),
                'personal' => $personal,
                'person' => $row->person_column,
                'parent_table' => $row->parent_table,
                'parent_column' => $row->parent_column,
                'api_writes' => (bool) $row->api_writes,
                'metas' => $types,
                'labels' => $labels,
            ];
        }

        return $all;
    }
}
