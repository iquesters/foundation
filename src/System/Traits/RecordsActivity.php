<?php

namespace Iquesters\Foundation\System\Traits;

use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Casts\MasterStatus;

/**
 * Records in the activity log when a record of this model is made, changed or deleted.
 * The model says what to call it, and which columns may be shown:
 *
 *     use RecordsActivity;
 *     protected string $activityName = 'event.event';        // → event.event_created, …_changed, …_deleted
 *     protected array $activityFields = ['title', 'status', 'starts_at'];
 *
 * Only these columns are compared: a change of anything else is not an entry. The module
 * lists the words of the three actions (ActivityLog::actions()). For an action that isn't a
 * change of one record (check-in, a download), call ActivityLog::record() where it happens.
 *
 * Query updates (->where()->update()) and saveQuietly() don't pass here: record those by hand.
 */
trait RecordsActivity
{
    public static function bootRecordsActivity(): void
    {
        static::created(fn ($record) => ActivityLog::record($record->activityName.'_created', $record));

        static::updated(function ($record) {
            $changes = [];
            foreach (array_intersect_key($record->getChanges(), array_flip($record->activityFields ?? [])) as $field => $new) {
                $changes[$field] = [MasterStatus::word($record, $field, $record->getRawOriginal($field)), MasterStatus::word($record, $field, $new)];
            }
            ActivityLog::recordChange($record->activityName.'_changed', $record, $changes);
        });

        static::deleted(fn ($record) => ActivityLog::record($record->activityName.'_deleted', $record));
    }
}
