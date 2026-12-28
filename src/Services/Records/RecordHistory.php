<?php

namespace Iquesters\Foundation\Services\Records;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Jobs\RecordHistoryJob;
use Iquesters\Foundation\Services\Entity\EntityScope;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\EntityDefinitions;
use Iquesters\Foundation\Support\LogMask;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * What one save did, for its history: noted while it saves, written a moment later by one queued
 * job (RecordHistoryJob), so nobody waits for it.
 *
 * Every record that was made, changed or deleted is an entry in the activity log; a change has the
 * old and the new value of each field. Values about a person are hidden here, before they get into
 * the queue. Not the users table: user-management records what happens to accounts itself.
 */
final class RecordHistory
{
    use Loggable;

    /** @var array<string, array{0: string, 1: array{0: string, 1: string}, 2: array<string, mixed>, 3: ?int}> "table:uid" => action, record, details, organisation */
    private array $entries = [];

    /** @var array{0: string, 1: array{0: string, 1: string}, 2: array<string, mixed>, 3: ?int}|null in place of */
    private ?array $said = null;

    /** @var list<array{slug: string, uid: string, new: bool, payload: array<string, mixed>}> */
    private array $records = [];

    public function created(string $table, object $record): void
    {
        $this->note('foundation.record_created', $table, $record);
    }

    public function deleted(string $table, object $record): void
    {
        $this->note('foundation.record_deleted', $table, $record);
    }

    /** @param array<string, array{0: mixed, 1: mixed}> $changes field => [old, new]; none: no entry */
    public function changed(string $table, object $record, array $changes): void
    {
        $personal = EntityDefinitions::personal($table);
        $details = [];
        foreach ($changes as $field => $values) {
            foreach (['old', 'new'] as $i => $when) {
                // Masked under the field's own name (a mobile number, a password).
                $value = LogMask::context([$field => $values[$i]])[$field];
                $details["{$when}.{$field}"] = in_array($field, $personal, true) && filled($value) ? ActivityLog::PERSONAL : $value;
            }
        }
        if ($details !== []) {
            $this->note('foundation.record_changed', $table, $record, $details);
        }
    }

    /**
     * One entry in the module's own words (ActivityLog::actions()), in place of one for each record.
     *
     * @param  array{0: string, 1: string}  $record  its table and uid
     * @param  array<string, mixed>  $details  plain values, nothing about a person
     */
    public function say(string $action, array $record, array $details = [], ?int $organisationId = null): void
    {
        $this->said = [$action, $record, $details, $organisationId];
    }

    /**
     * A history in the module's own tables: the job makes this record through a business entity,
     * by the same person and with the time of this save. Give ids, no personal values. An
     * organisation_id this person has no access to refuses the save.
     *
     * @return string the uid it will have
     */
    public function record(string $businessEntity, array $payload): string
    {
        self::assertInScope($payload);
        $uid = Uid::make();
        $this->records[] = ['slug' => $businessEntity, 'uid' => $uid, 'new' => true, 'payload' => $payload];

        return $uid;
    }

    /**
     * The same for a record of that history that is there already, e.g. a press that is undone.
     * The module has checked whose it is: it may still be in the queue, so that can't be done here.
     * The last change wins, to the second: one that is tried again after a later one was written is
     * left out as a whole. It may be written twice, so give rows with their uid.
     */
    public function change(string $businessEntity, string $uid, array $payload): void
    {
        self::assertInScope($payload);
        $this->records[] = ['slug' => $businessEntity, 'uid' => $uid, 'new' => false, 'payload' => $payload];
    }

    /**
     * Put the job in the queue. In the transaction of the save where the queue is a table of the
     * same database: then both are there or neither. Otherwise after the commit, and a queue that
     * doesn't work never breaks a save that worked.
     */
    public function queue(): void
    {
        $entries = $this->activities();
        if ($entries === [] && $this->records === []) {
            return;
        }
        $job = new RecordHistoryJob($entries, $this->records, Author::current(), Author::time()->format('Y-m-d H:i:s'));

        if (self::queueIsInThisDatabase()) {
            Bus::dispatch($job->beforeCommit());

            return;
        }
        DB::afterCommit(function () use ($job) {
            try {
                Bus::dispatch($job);
            } catch (\Throwable $e) {
                self::logError('The history of a save was not queued', ['error' => $e->getMessage()]);
            }
        });
    }

    /** The job doesn't know what this person may do, so it is checked now. Nobody signed in: the system itself. */
    private static function assertInScope(array $payload): void
    {
        if (! auth()->check()) {
            return;
        }
        foreach ($payload as $key => $value) {
            if ($key === 'meta') {
                continue;
            }
            // "run__organisation_id", or "organisation_id" in a list of rows.
            is_array($value)
                ? self::assertInScope($value)
                : app(EntityScope::class)->assertWritePayloadInScope([Str::afterLast((string) $key, '__') => $value]);
        }
    }

    private function note(string $action, string $table, object $record, array $details = []): void
    {
        $model = UserModel::name();
        if (class_exists($model) && (new $model)->getTable() === $table) {
            return;
        }
        $uid = (string) ($record->uid ?? $record->id ?? '');
        $known = $this->entries["{$table}:{$uid}"] ?? null;
        // Made in this save, and filled in further: that it was made says it all.
        if ($known && $action === 'foundation.record_changed') {
            [$action, $details] = [$known[0], $known[0] === $action ? array_replace($known[2], $details) : $known[2]];
        }
        $this->entries["{$table}:{$uid}"] = [$action, [$table, $uid], $details, isset($record->organisation_id) ? (int) $record->organisation_id : null];
    }

    /** @return list<array<string, mixed>> the entries as the activity log keeps them */
    private function activities(): array
    {
        if (ActivityLog::paused()) {
            return [];
        }
        $noted = $this->said ? [$this->said] : array_values($this->entries);
        // The rows of a record belong to its organisation too.
        $organisation = array_values(array_filter(array_column($this->entries, 3)))[0] ?? null;
        $roles = $entries = [];
        foreach ($noted as [$action, $record, $details, $own]) {
            $own ??= $organisation;
            $entries[] = $entry = ActivityLog::entry($action, $record, $details, $own, null, $roles[$own ?? 0] ?? null);
            $roles[$own ?? 0] = $entry['role'];
        }

        return $entries;
    }

    private static function queueIsInThisDatabase(): bool
    {
        $queue = config('queue.connections.'.config('queue.default'));

        return ($queue['driver'] ?? null) === 'database'
            && ($queue['connection'] ?? null ?: DB::getDefaultConnection()) === DB::getDefaultConnection();
    }
}
