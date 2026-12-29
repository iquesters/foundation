<?php

namespace Iquesters\Foundation\Services\Records;

use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Services\Entity\EntityScope;

/**
 * One save through the entity API or a business entity, whole or not at all: what the rules
 * prepare, the records, and the job that writes their history.
 */
final class RecordSaver
{
    /**
     * @param  RecordRules|null  $rules  null: the caller has checked who may, and saves the input as it is
     * @param  callable(array, RecordHistory): object  $save  saves the input, notes what changed, returns the record
     */
    public function run(?RecordRules $rules, string $action, ?string $uid, array $input, callable $save): object
    {
        if ($rules && ! $rules->allows(auth()->user(), $action, $uid, $input)) {
            throw new \RuntimeException('Record not found');
        }

        $organisation = $rules instanceof OfOrganisation ? $rules->organisationId() : null;

        return DB::transaction(fn () => EntityScope::alsoIn($organisation, function () use ($rules, $action, $uid, $input, $save) {
            $history = new RecordHistory;
            $record = $save($rules ? $rules->prepare($action, $uid, $input) : $input, $history);
            $rules?->history($action, $record, $history);
            $history->queue();

            return $record;
        }));
    }
}
