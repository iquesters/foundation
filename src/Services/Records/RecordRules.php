<?php

namespace Iquesters\Foundation\Services\Records;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * A module's own rules for saving through a business entity, or through one table of the entity
 * API. With them the module says who may save (not only super admins, and also a table whose
 * definition has api_writes false), what is saved, what its history says and what the answer is:
 *
 *     // The module's service provider, boot()
 *     app(RecordRulesRegistry::class)->forBusinessEntity('event-agenda', AgendaRun::class);
 *     app(RecordRulesRegistry::class)->forTable('events', AgendaLinkRules::class);
 *
 * For writing only: reading keeps its normal permission check. $action is "create", "update" or
 * "delete"; $uid is null for "create"; $input is what was sent, added fields under "meta".
 *
 * $record is for a business entity as its API gives it. For one table it is the row as the table
 * has it (a status is its master data id, every column is there): don't return it from saved(),
 * choose what the page needs or use EntityPresenter::one().
 */
interface RecordRules
{
    /** May this person do it? No: the answer is 404, as for a record that isn't there. */
    public function allows(?Authenticatable $user, string $action, ?string $uid, array $input): bool;

    /**
     * What to save, in the shape of a normal request. In the transaction, so rows locked here stay
     * locked until it is saved (lock before the first read). Refuse with RecordRefused or a
     * ValidationException: nothing is saved. For "delete" the result isn't used.
     */
    public function prepare(string $action, ?string $uid, array $input): array;

    /**
     * After saving, still in the transaction: the module's own words for the history, and its own
     * history tables (RecordHistory::say(), record(), change()). Nothing here: the normal entries.
     */
    public function history(string $action, object $record, RecordHistory $history): void;

    /** After the commit: the answer's data, or a RecordAnswer with it and the message people read. */
    public function saved(string $action, object $record): mixed;
}
