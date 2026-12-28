<?php

namespace Iquesters\Foundation\Services\Entity;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Constants\EntityStatus;
use Iquesters\Foundation\Http\Query\DynamicEntityListQuery;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Data access for the generic entity API: list/find/create/update/soft-delete
 * on an entity table and its meta table. Callers must have run the allowlist
 * (EntitySchemaResolver::ensureEntityTableExists) and permission checks first.
 *
 * Records are as the table has them: a column with a master data id holds the id
 * (EntityPresenter turns it into the word). What a write changed is noted in the
 * RecordHistory given to it.
 */
class EntityRepository
{
    use Loggable;

    public function __construct(
        private readonly EntitySchemaResolver $schema,
        private readonly EntityScope $scope,
        private readonly EntityValueNormalizer $normalizer,
    ) {}

    /** @return array{0: int, 1: Collection} [total count, page of records with meta] */
    public function paginate(string $table, array $filters, array $sorts, int $offset, int $length, ?string $search = null): array
    {
        [$main, $meta] = $this->schema->fieldDefinitions($table);

        $query = $this->visible($table);
        $this->scope->applyToQuery($query, $table);

        $listQuery = (new DynamicEntityListQuery($query, $table, $main, $meta, $this->schema->metaTable($table), $this->schema->masterDataColumns($table)))
            ->applyFilters($filters)
            ->applySearch($search)
            ->applySort($sorts);

        $total = $listQuery->count();

        return [$total, $this->attachMeta($table, $listQuery->paginate($offset, $length))];
    }

    public function find(string $table, string $reference): ?object
    {
        $reference = $this->current($table, $reference);
        $record = $this->visible($table)
            ->where($this->schema->referenceColumn($table, $reference), $reference)
            ->first();

        if (! $record) {
            return null;
        }

        $this->scope->assertRecordInScope($table, $record);

        return $this->attachMeta($table, collect([$record]))->first();
    }

    public function idFor(string $table, string $reference): ?int
    {
        $reference = $this->current($table, $reference);
        $id = $this->visible($table)->where($this->schema->referenceColumn($table, $reference), $reference)->value('id');

        return $id ? (int) $id : null;
    }

    public function create(string $table, array $mainData, array $metaData, ?RecordHistory $history = null): object
    {
        $mainData = $this->withSystemDefaults($table, $mainData, false);

        $record = DB::transaction(function () use ($table, $mainData, $metaData) {
            $model = $this->modelFor($table);
            if ($model) {
                // Through the model, so its save logic (e.g. password rules) runs.
                $instance = new $model;
                $instance->forceFill($mainData)->save();
                $id = (int) $instance->getKey();
            } else {
                $id = DB::table($table)->insertGetId($mainData);
            }
            // Meta rows are written in the same transaction so partial writes don't survive failures.
            $this->insertMeta($table, $id, $metaData);

            return DB::table($table)->where('id', $id)->first();
        });
        $history?->created($table, $record);

        return $this->attachMeta($table, collect([$record]))->first();
    }

    public function update(string $table, string $reference, array $mainData, array $metaData, ?RecordHistory $history = null): object
    {
        unset($mainData['id'], $mainData['uid']);
        $mainData = $this->withSystemDefaults($table, $mainData, true);

        $record = DB::transaction(function () use ($table, $reference, $mainData, $metaData, $history) {
            $existing = $this->lockedExisting($table, $reference);
            $metaBefore = $history ? $this->metaValues($table, (int) $existing->id, array_keys($metaData)) : [];
            $mainData = $this->withMissingCreateAudit($mainData, $existing);

            if (! empty($mainData)) {
                $model = $this->modelFor($table);
                if ($model) {
                    // Through the model: a password change runs its revocation and audit.
                    $model::query()->findOrFail($existing->id)->forceFill($mainData)->save();
                } else {
                    DB::table($table)->where('id', $existing->id)->update($mainData);
                }
            }

            $this->upsertMeta($table, (int) $existing->id, $metaData);

            $record = DB::table($table)->where('id', $existing->id)->first();
            $history?->changed($table, $record, $this->changes($table, $existing, $record)
                + $this->metaChanges($metaBefore, $metaData));

            return $record;
        });

        return $this->attachMeta($table, collect([$record]))->first();
    }

    /**
     * Its status becomes "deleted"; a row whose status list has no such status is really deleted.
     *
     * @param  bool  $orRemove  a table without a status column: really delete the row, instead of refusing
     */
    public function softDelete(string $table, string $reference, ?RecordHistory $history = null, bool $orRemove = false): object
    {
        $hasStatus = $this->schema->hasColumn($table, 'status');
        if (! $hasStatus && ! $orRemove) {
            throw new \InvalidArgumentException("Table {$table} does not support soft delete because it has no status column.");
        }

        $record = DB::transaction(function () use ($table, $reference, $hasStatus) {
            $existing = $this->lockedExisting($table, $reference);
            $deleted = $hasStatus ? $this->schema->statusValue($table, EntityStatus::DELETED) : null;

            if ($deleted === null) {
                DB::table($table)->where('id', $existing->id)->delete();

                return $existing;
            }

            DB::table($table)->where('id', $existing->id)->update($this->softDeletePayload($table, $deleted));

            return DB::table($table)->where('id', $existing->id)->first();
        });
        $history?->deleted($table, $record);

        return $this->attachMeta($table, collect([$record]))->first();
    }

    public function attachMeta(string $table, Collection $records): Collection
    {
        $metaTable = $this->schema->metaTable($table);

        if (! $metaTable || $records->isEmpty()) {
            return $records;
        }

        $ids = $records->pluck('id')->filter()->values();

        if ($ids->isEmpty()) {
            return $records->map(function ($item) {
                $item->meta = [];

                return $item;
            });
        }

        $metas = DB::table($metaTable)->whereIn('ref_parent', $ids)->get();
        if ($statuses = $this->schema->masterDataColumns($metaTable)['status'] ?? null) {
            // An answer shows the metas as they are here: the word, never the id.
            $metas->each(fn ($row) => $row->status = MasterList::keyOf($statuses, $row->status));
        }
        $grouped = $metas->groupBy('ref_parent');

        return $records->map(function ($item) use ($grouped) {
            $item->meta = $grouped[$item->id] ?? [];

            return $item;
        });
    }

    /**
     * Base query that hides soft-deleted rows (status = 'deleted'), so they are
     * not listed and behave as "not found" for show/update/delete.
     */
    private function visible(string $table): Builder
    {
        $query = DB::table($table);
        $deleted = $this->schema->statusValue($table, EntityStatus::DELETED);

        if ($deleted !== null) {
            $query->where(function ($q) use ($table, $deleted) {
                $q->where("{$table}.status", '<>', $deleted)->orWhereNull("{$table}.status");
            });
        }

        return $query;
    }

    /** @return array<string, array{0: mixed, 1: mixed}> the fields that are different now, in words, without the system's columns */
    private function changes(string $table, object $before, object $after): array
    {
        $changes = [];
        $masterData = $this->schema->masterDataColumns($table);
        $system = array_diff(EntitySchemaResolver::SYSTEM_COLUMNS, ['status']);

        foreach (array_diff_key((array) $after, array_flip($system)) as $column => $new) {
            $old = $before->{$column} ?? null;
            if ($old !== $new) {
                $list = $masterData[$column] ?? null;
                $changes[$column] = $list === null ? [$old, $new] : [MasterList::keyOf($list, $old), MasterList::keyOf($list, $new)];
            }
        }

        return $changes;
    }

    /** @return array<string, array{0: ?string, 1: ?string}> the added fields that are different now */
    private function metaChanges(array $before, array $written): array
    {
        $changes = [];
        foreach ($written as $key => $value) {
            $new = $this->normalizer->metaValue($value);
            if (($before[$key] ?? null) !== $new) {
                $changes[$key] = [$before[$key] ?? null, $new];
            }
        }

        return $changes;
    }

    /** @return array<string, ?string> meta_key => value, of these keys */
    private function metaValues(string $table, int $recordId, array $keys): array
    {
        $metaTable = $this->schema->metaTable($table);

        return ! $metaTable || $keys === []
            ? []
            : DB::table($metaTable)->where('ref_parent', $recordId)->whereIn('meta_key', $keys)->pluck('meta_value', 'meta_key')->all();
    }

    /**
     * An old ULID (an older app or a saved link) for a table its module has moved to UUIDv7
     * (it has `legacy_uid`, see Database\UidUpgrade): the uid it became. Otherwise as given;
     * also after a rollback, which puts the ULIDs back in `uid` and keeps `legacy_uid`.
     */
    private function current(string $table, string $reference): string
    {
        if (! Uid::isLegacy($reference) || ! $this->schema->hasColumn($table, 'legacy_uid')) {
            return $reference;
        }
        if (DB::table($table)->where('uid', $reference)->exists()) {
            return $reference;
        }

        return Uid::fromLegacy($reference);
    }

    /** The row as it is now, locked until the save is done: what the history compares with is nobody else's change. */
    private function lockedExisting(string $table, string $reference): object
    {
        $reference = $this->current($table, $reference);
        $existing = $this->visible($table)
            ->where($this->schema->referenceColumn($table, $reference), $reference)
            ->lockForUpdate()
            ->first();

        if (! $existing) {
            throw new \RuntimeException('Record not found');
        }

        $this->scope->assertRecordInScope($table, $existing);

        return $existing;
    }

    /**
     * The Eloquent model that must write this table, or null for plain queries.
     * The users table: the user model owns password writes (locking, revoking
     * old credentials), which raw query-builder writes would skip.
     */
    private function modelFor(string $table): ?string
    {
        $model = UserModel::name();

        return class_exists($model) && (new $model)->getTable() === $table ? $model : null;
    }

    private function withSystemDefaults(string $table, array $data, bool $isUpdate): array
    {
        $columns = $this->schema->columns($table);
        $userId = Author::current();
        $now = Author::time();

        $set = function (string $column, mixed $value) use (&$data, $columns) {
            if (in_array($column, $columns, true) && ! array_key_exists($column, $data)) {
                $data[$column] = $value;
            }
        };

        if (! $isUpdate) {
            if (in_array('uid', $columns, true) && empty($data['uid'])) {
                $data['uid'] = Uid::makeFor($table);
            }
            if (($active = $this->schema->statusValue($table, EntityStatus::ACTIVE)) !== null) {
                $set('status', $active);
            }
            $set('created_by', $userId);
            $set('created_at', $now);
        }

        $set('updated_by', $userId);
        $set('updated_at', $now);

        return $data;
    }

    private function withMissingCreateAudit(array $data, object $existing): array
    {
        if (property_exists($existing, 'created_at') && empty($existing->created_at) && ! array_key_exists('created_at', $data)) {
            $data['created_at'] = Author::time();
        }

        if (property_exists($existing, 'created_by') && $existing->created_by === null && ! array_key_exists('created_by', $data)) {
            $data['created_by'] = Author::current();
        }

        return $data;
    }

    private function softDeletePayload(string $table, string|int $deleted): array
    {
        $payload = ['status' => $deleted];
        $userId = Author::current();
        $now = Author::time();

        foreach (['updated_by' => $userId, 'updated_at' => $now, 'deleted_by' => $userId, 'deleted_at' => $now] as $column => $value) {
            if ($this->schema->hasColumn($table, $column)) {
                $payload[$column] = $value;
            }
        }

        return $payload;
    }

    private function insertMeta(string $table, int $recordId, array $metaData): void
    {
        $metaTable = $this->schema->metaTable($table);

        if (! $metaTable || empty($metaData)) {
            return;
        }

        foreach ($metaData as $key => $value) {
            $row = ['ref_parent' => $recordId, 'meta_key' => $key, 'meta_value' => $this->normalizer->metaValue($value)];
            DB::table($metaTable)->insert($this->metaAuditColumns($metaTable, $row, true));
        }
    }

    private function upsertMeta(string $table, int $recordId, array $metaData): void
    {
        $metaTable = $this->schema->metaTable($table);

        if (! $metaTable || empty($metaData)) {
            return;
        }

        foreach ($metaData as $key => $value) {
            $exists = DB::table($metaTable)->where('ref_parent', $recordId)->where('meta_key', $key)->exists();

            DB::table($metaTable)->updateOrInsert(
                ['ref_parent' => $recordId, 'meta_key' => $key],
                $this->metaAuditColumns($metaTable, ['meta_value' => $this->normalizer->metaValue($value)], ! $exists)
            );
        }
    }

    private function metaAuditColumns(string $metaTable, array $row, bool $isNew): array
    {
        $userId = Author::current();
        $now = Author::time();
        $values = ['status' => $this->schema->statusValue($metaTable, EntityStatus::ACTIVE), 'updated_by' => $userId, 'updated_at' => $now];

        if ($isNew) {
            $values += ['created_by' => $userId, 'created_at' => $now];
        }

        foreach ($values as $column => $value) {
            if ($this->schema->hasColumn($metaTable, $column)) {
                $row[$column] = $value;
            }
        }

        return $row;
    }
}
