<?php

namespace Iquesters\Foundation\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Iquesters\Foundation\Support\BusinessEntity\BusinessEntityDefinition;

/**
 * A business entity record was created, updated or deleted through the
 * business entity API. Goes out after the outermost transaction committed.
 * $record is the record as the API returns it.
 */
final class BusinessEntityRecordSaved implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public const CREATED = 'created';

    public const UPDATED = 'updated';

    public const DELETED = 'deleted';

    public function __construct(
        public readonly BusinessEntityDefinition $definition,
        public readonly object $record,
        public readonly string $action,
    ) {}
}
