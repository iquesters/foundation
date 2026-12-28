<?php

namespace Iquesters\Foundation\Services\Entity;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Iquesters\Foundation\Helpers\DateTimeHelper;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\MasterList;

/**
 * Shapes entity records for API responses: redacts sensitive fields and adds
 * a detail summary (last editor name + display time).
 */
class EntityPresenter
{
    public const SENSITIVE_FIELDS = [
        'password', 'remember_token', 'token', 'access_token', 'refresh_token', 'secret', 'api_key',
    ];

    public function __construct(private readonly EntitySchemaResolver $schema) {}

    /** @param string|null $table theirs: its master data ids become words */
    public function many(iterable $records, ?string $table = null): Collection
    {
        $records = collect($records);

        if ($records->isEmpty()) {
            return $records;
        }

        $userNames = $this->userNames($records);

        $masterData = $table === null ? [] : $this->schema->masterDataColumns($table);

        return $records->map(function ($record) use ($userNames, $masterData) {
            $record = $this->redact($record);
            foreach (array_intersect_key($masterData, (array) $record) as $column => $list) {
                $record->{$column} = MasterList::keyOf($list, $record->{$column});
            }
            $record->detail_summary = $this->summary($record, $userNames);

            return $record;
        });
    }

    public function one(object $record, ?string $table = null): object
    {
        return $this->many([$record], $table)->first();
    }

    /** One value of a row, for an answer: nothing for a sensitive field, the word for a master data id. */
    public function value(string $table, string $column, mixed $value): mixed
    {
        $list = $this->schema->masterDataColumns($table)[$column] ?? null;

        return match (true) {
            $this->isSensitive($column) => null,
            $list !== null => MasterList::keyOf($list, $value),
            default => $value,
        };
    }

    public function redact(object $record): object
    {
        foreach (self::SENSITIVE_FIELDS as $field) {
            if (property_exists($record, $field)) {
                unset($record->{$field});
            }
        }

        if (isset($record->meta) && is_iterable($record->meta)) {
            foreach ($record->meta as $metaItem) {
                if (isset($metaItem->meta_key) && $this->isSensitive((string) $metaItem->meta_key)) {
                    $metaItem->meta_value = '***REDACTED***';
                }
            }
        }

        return $record;
    }

    public function isSensitive(string $field): bool
    {
        $field = Str::lower($field);

        foreach (self::SENSITIVE_FIELDS as $sensitive) {
            if ($field === $sensitive || Str::contains($field, $sensitive)) {
                return true;
            }
        }

        return false;
    }

    private function userNames(Collection $records): array
    {
        if (! Schema::hasTable('users')) {
            return [];
        }

        $ids = $records
            ->flatMap(fn ($r) => [$r->updated_by ?? null, $r->created_by ?? null])
            ->filter(fn ($id) => ! is_null($id) && $id !== '')
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        return DB::table('users')->whereIn('id', $ids)->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();
    }

    private function summary(object $record, array $userNames): array
    {
        $userId = $record->updated_by ?? $record->created_by ?? null;
        $timestamp = $record->updated_at ?? $record->created_at ?? null;

        // Only a table that keeps authors: without these columns there is nobody to name.
        $keepsAuthors = property_exists($record, 'created_by') || property_exists($record, 'updated_by');

        return [
            'user_name' => $keepsAuthors ? Author::name($userId, $userNames[$userId ?? 0] ?? null) : null,
            'display_datetime' => DateTimeHelper::displayDateTime($timestamp),
        ];
    }
}
