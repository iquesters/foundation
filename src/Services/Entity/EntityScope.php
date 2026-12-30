<?php

namespace Iquesters\Foundation\Services\Entity;

/**
 * Row-level access scoping (e.g. multi-tenant organisation_id).
 *
 * Any table with a scoped column is restricted to the IDs an EntityScopeResolver
 * (tagged 'entity-scope-resolvers') resolves for the current actor. If no
 * resolver claims the column, access fails closed rather than exposing every row.
 * Only a queued job of ours goes without: see withoutActor().
 */
class EntityScope
{
    public const SCOPED_COLUMNS = ['organisation_id'];

    /** While withoutActor() runs. */
    private static bool $withoutActor = false;

    /** The organisation that is open too while alsoIn() runs. */
    private static ?int $alsoIn = null;

    public function __construct(private readonly EntitySchemaResolver $schema) {}

    /**
     * What $work reads and writes is of any organisation: a job that writes what someone saved
     * earlier, with nobody signed in. Who may was checked before it went into the queue.
     */
    public static function withoutActor(callable $work): mixed
    {
        $before = self::$withoutActor;
        self::$withoutActor = true;
        try {
            return $work();
        } finally {
            self::$withoutActor = $before;
        }
    }

    /**
     * What $work reads and writes may also be of this one organisation: a save that a module's own
     * rules allowed to someone who isn't in it (Services\Records\OfOrganisation). Null opens none;
     * inside another alsoIn() that one's stays open (a save within a save).
     */
    public static function alsoIn(?int $organisationId, callable $work): mixed
    {
        $before = self::$alsoIn;
        self::$alsoIn = $organisationId ?? $before;
        try {
            return $work();
        } finally {
            self::$alsoIn = $before;
        }
    }

    /** Restrict a query to the scope-column values the current actor may access. */
    public function applyToQuery($query, string $table): void
    {
        foreach ($this->scopedColumns($table) as $column) {
            $query->whereIn($column, $this->allowedIds($column));
        }
    }

    /**
     * Deny access to an out-of-scope record with the same 'Record not found'
     * error used for missing rows, so the two are indistinguishable.
     */
    public function assertRecordInScope(string $table, object $record): void
    {
        foreach ($this->scopedColumns($table) as $column) {
            $value = $record->{$column} ?? null;

            if ($value === null || ! in_array((int) $value, $this->allowedIds($column), true)) {
                throw new \RuntimeException('Record not found');
            }
        }
    }

    /** Reject a payload that targets a scope value the actor may not write. */
    public function assertWritePayloadInScope(array $mainData): void
    {
        foreach (self::SCOPED_COLUMNS as $column) {
            if (self::$withoutActor || ! array_key_exists($column, $mainData)) {
                continue;
            }

            if (! in_array((int) $mainData[$column], $this->allowedIds($column), true)) {
                throw new \InvalidArgumentException("You do not have access to the specified {$column}.");
            }
        }
    }

    /** @return array<string> the columns that limit who gets a row of this table */
    private function scopedColumns(string $table): array
    {
        return self::$withoutActor ? [] : array_intersect(self::SCOPED_COLUMNS, $this->schema->columns($table));
    }

    /** @return array<int> */
    public function allowedIds(string $column): array
    {
        foreach (app()->tagged('entity-scope-resolvers') as $resolver) {
            $allowed = $resolver->resolveAllowedIds($column);

            if ($allowed !== null) {
                return self::$alsoIn !== null && $column === 'organisation_id' ? [...$allowed, self::$alsoIn] : $allowed;
            }
        }

        throw new \RuntimeException("No access-scope resolver is registered for the '{$column}' column.");
    }
}
