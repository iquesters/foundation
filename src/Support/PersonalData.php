<?php

namespace Iquesters\Foundation\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Services\Entity\EntitySchemaResolver;

/**
 * Everything the modules keep about one person, for a person who asks for their data and for
 * an official request (person:export). It reads the entity definitions, so a new table is in
 * it as soon as its entity says whose record it is ('person' => 'user_id'); its lists (tables
 * with 'parent') and added fields (metas) come with it.
 *
 * Passwords, tokens and codes are never in it, nor the technical columns.
 */
final class PersonalData
{
    private const SKIP = ['id', 'legacy_uid', 'created_by', 'updated_by', 'deleted_by', 'ref_parent', 'model_type', 'model_id'];

    private const SECRET = '/password|secret|token|otp|credential|private_?key|code_hash/i';

    private const MAX_DEPTH = 4;

    /** @var array<string, array<int, string>> */
    private array $columns = [];

    /** @return array<string, array<int, array<string, mixed>>> what it is ("Event registrations") => its records */
    public function of(int $userId): array
    {
        $data = [];
        foreach (EntityDefinitions::all() as $table => $definition) {
            $column = $definition['person'];
            if (! $column || ! in_array($column, $this->columns($table), true)) {
                continue;
            }
            $rows = DB::table($table)->where($column, $userId)
                // A table shared by several kinds of owner says which kind it is.
                ->when($column === 'model_id' && in_array('model_type', $this->columns($table), true),
                    fn ($q) => $q->where('model_type', (new (UserModel::name()))->getMorphClass()))
                ->orderBy($this->columns($table)[0])->get()->all();
            if ($rows) {
                $data[$definition['label']] = $this->present($table, $rows, 1, [$column]);
            }
        }
        ksort($data);

        return $data;
    }

    /** @param array<int, object> $rows */
    private function present(string $table, array $rows, int $depth, array $skip = []): array
    {
        $labels = EntityDefinitions::of($table)['labels'] ?? [];
        $statuses = app(EntitySchemaResolver::class)->masterDataColumns($table);
        $ids = array_values(array_filter(array_map(fn ($row) => $row->id ?? null, $rows)));
        $metas = $this->metas($table, $ids);
        $lists = $depth < self::MAX_DEPTH && $ids ? $this->lists($table, $ids, $depth) : [];

        return array_map(function ($row) use ($labels, $statuses, $metas, $lists, $skip) {
            $record = [];
            foreach ((array) $row as $column => $value) {
                if ($value === null || in_array($column, self::SKIP, true) || in_array($column, $skip, true) || preg_match(self::SECRET, $column)) {
                    continue;
                }
                // A master data id: its key, as in the other tables.
                if (isset($statuses[$column])) {
                    $value = MasterList::keyOf($statuses[$column], $value) ?? $value;
                }
                $record[$labels[$column] ?? ucwords(str_replace('_', ' ', $column))] = $value;
            }
            foreach ($metas[$row->id ?? 0] ?? [] as $key => $value) {
                $record[ucfirst(str_replace(['_', '.'], ' ', $key))] = $value;
            }
            foreach ($lists as $label => $byParent) {
                if (isset($byParent[$row->id])) {
                    $record[$label] = $byParent[$row->id];
                }
            }

            return $record;
        }, $rows);
    }

    /** The tables that belong to this one: label => parent id => its records. */
    private function lists(string $table, array $ids, int $depth): array
    {
        $lists = [];
        foreach (EntityDefinitions::all() as $child => $definition) {
            $column = $definition['parent_column'];
            // One with a person of its own is listed by itself.
            if ($definition['parent_table'] !== $table || $child === $table || $definition['person'] || ! in_array($column, $this->columns($child), true)) {
                continue;
            }
            $rows = DB::table($child)->whereIn($column, $ids)->get()->all();
            $presented = $this->present($child, $rows, $depth + 1, [$column]);
            foreach ($rows as $i => $row) {
                $lists[$definition['label']][$row->{$column}][] = $presented[$i];
            }
        }

        return $lists;
    }

    /** @return array<int, array<string, string>> parent id => key => value */
    private function metas(string $table, array $ids): array
    {
        $metaTable = app(EntitySchemaResolver::class)->metaTable($table);
        if (! $metaTable || ! $ids) {
            return [];
        }
        $metas = [];
        foreach (DB::table($metaTable)->whereIn('ref_parent', $ids)->whereNotNull('meta_value')->get(['ref_parent', 'meta_key', 'meta_value']) as $meta) {
            if (! preg_match(self::SECRET, $meta->meta_key)) {
                $metas[$meta->ref_parent][$meta->meta_key] = $meta->meta_value;
            }
        }

        return $metas;
    }

    /** @return array<int, string> */
    private function columns(string $table): array
    {
        return $this->columns[$table] ??= Schema::hasTable($table) ? Schema::getColumnListing($table) : [];
    }
}
