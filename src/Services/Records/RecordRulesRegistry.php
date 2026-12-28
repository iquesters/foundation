<?php

namespace Iquesters\Foundation\Services\Records;

/** The rules modules gave (RecordRules), by business entity and by table. */
final class RecordRulesRegistry
{
    /** @var array<string, class-string<RecordRules>> slug => class */
    private array $businessEntities = [];

    /** @var array<string, class-string<RecordRules>> table => class */
    private array $tables = [];

    /** @param class-string<RecordRules> $rules */
    public function forBusinessEntity(string $slug, string $rules): void
    {
        $this->businessEntities[$slug] = $rules;
    }

    /** @param class-string<RecordRules> $rules */
    public function forTable(string $table, string $rules): void
    {
        $this->tables[$table] = $rules;
    }

    public function ofBusinessEntity(string $slug): ?RecordRules
    {
        return isset($this->businessEntities[$slug]) ? app($this->businessEntities[$slug]) : null;
    }

    public function ofTable(string $table): ?RecordRules
    {
        return isset($this->tables[$table]) ? app($this->tables[$table]) : null;
    }
}
