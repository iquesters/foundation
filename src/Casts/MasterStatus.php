<?php

namespace Iquesters\Foundation\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Iquesters\Foundation\Support\MasterList;

/**
 * A column that holds the id of a master data row, used in the code as its key:
 *
 *     protected $casts = ['status' => MasterStatus::class.':entity_status'];
 *
 *     $record->status = 'active';      // the database gets 412
 *     $record->status === 'active';    // true
 *
 * Not used by queries, insert() and upsert(): there MasterList::id('entity_status', 'active').
 */
final class MasterStatus implements CastsAttributes
{
    public function __construct(private readonly string $list) {}

    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : MasterList::keyOf($this->list, $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?int
    {
        return $value === null ? null : MasterList::id($this->list, (string) $value);
    }

    /** What a column's raw value says: the key where the column has this cast, else the value itself. */
    public static function word(Model $model, string $column, mixed $raw): mixed
    {
        $cast = $model->getCasts()[$column] ?? '';

        return $raw !== null && is_string($cast) && str_starts_with($cast, self::class.':')
            ? MasterList::keyOf(Str::after($cast, ':'), $raw)
            : $raw;
    }
}
