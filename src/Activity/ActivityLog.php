<?php

namespace Iquesters\Foundation\Activity;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Foundation\Models\ActivityMeta;
use Iquesters\Foundation\Security\HostAccess;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\EntityDefinitions;
use Iquesters\Foundation\Support\LogMask;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * The activity log: who did what, when, for people to read (the Laravel log is for
 * developers and is thrown away).
 *
 * Simple changes of a record: the model uses System\Traits\RecordsActivity. Anything else is
 * one line where it happens, after it worked:
 *
 *     ActivityLog::record('event.checked_in', $registration, ['gate' => 'Main gate'], $event->organisation_id);
 *
 * Each module lists its actions and their words in its service provider's boot():
 *
 *     ActivityLog::actions('event', ['checked_in' => 'Checked in a registration', …]);
 *
 * An entry says who (and in which role), the action, the record, the organisation, from where
 * (app, website, host, api, job, console) and when. Details, what changed ("old.status",
 * "new.status"), the IP address and the device are its metas; values about a person are never
 * kept, only that they changed. Recording never stops the action: a failure is a log line.
 */
final class ActivityLog
{
    use Loggable;

    /** Kept in place of a personal value. */
    public const PERSONAL = '(personal, not kept)';

    /** Metas that say where from; deleted earlier than the entry (activity:prune). */
    public const DEVICE_KEYS = ['ip', 'device'];

    private const MAX_VALUE = 500;

    /** @var array<string, string> "event.checked_in" => "Checked in a registration" */
    private static array $texts = [];

    private static int $paused = 0;

    /** @param array<string, string> $texts what was done => its words, in the past tense */
    public static function actions(string $module, array $texts): void
    {
        foreach ($texts as $action => $text) {
            self::$texts["{$module}.{$action}"] = $text;
        }
    }

    /** @return array<string, string> every action the modules listed */
    public static function texts(): array
    {
        return self::$texts;
    }

    /** "event.checked_in" → "Checked in a registration" */
    public static function text(string $action): string
    {
        return self::$texts[$action] ?? ucfirst(str_replace(['.', '_', '-'], ' ', $action));
    }

    /**
     * @param  Model|array{0: string, 1: string}|null  $record  the record, or its table and uid
     * @param  array<string, mixed>  $details  plain values, e.g. ['gate' => 'Main gate', 'guests' => 3]
     * @param  int|null  $organisationId  left out: the record's own
     * @param  int|null  $userId  who; left out: the signed-in person; Author::SYSTEM (0): the system itself, also while someone is signed in
     */
    public static function record(string $action, Model|array|null $record = null, array $details = [], ?int $organisationId = null, ?int $userId = null): ?Activity
    {
        if (self::$paused > 0) {
            return null;
        }

        try {
            return self::write(self::entry($action, $record, $details, $organisationId, $userId));
        } catch (\Throwable $e) {
            self::logWarning('An activity was not recorded', ['action' => $action, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * The entry of record(), not written yet: with everything only this request knows (who, when,
     * from where), so a queued job can write it (writeOnce()). Its values are masked and cut here.
     *
     * @param  string|null  $role  known already (an entry of the same person and organisation): not looked up again
     * @return array<string, mixed> the columns, and 'metas'
     */
    public static function entry(string $action, Model|array|null $record = null, array $details = [], ?int $organisationId = null, ?int $userId = null, ?string $role = null): array
    {
        $bySystem = $userId === Author::SYSTEM;
        $user = ! $bySystem && ($userId === null || $userId === (int) auth()->id()) ? auth()->user() : null;
        $userId = $bySystem ? null : ($userId ?? ($user ? (int) $user->getAuthIdentifier() : null));
        $organisationId ??= self::organisationOf($record);
        $now = now()->format('Y-m-d H:i:s');

        return [
            'uid' => Uid::make(),
            'action' => mb_substr($action, 0, 100),
            'user_id' => $userId,
            'role' => $role ?? self::roleOf($user, $userId, $organisationId),
            'record_type' => $record instanceof Model ? $record->getTable() : ($record[0] ?? null),
            'record_uid' => $record instanceof Model ? (string) ($record->getAttribute('uid') ?: $record->getKey()) : ($record[1] ?? null),
            'organisation_id' => $organisationId,
            'source' => self::source($user),
            'request_id' => self::requestId(),
            'created_by' => $userId ?? Author::SYSTEM,
            'updated_by' => $userId ?? Author::SYSTEM,
            'created_at' => $now,
            'updated_at' => $now,
            'metas' => self::metas($details + ($bySystem ? [] : self::device())),
        ];
    }

    /**
     * Write entries made by entry(). A job may run twice: an entry that is there already is left out.
     *
     * @param  array<int, array<string, mixed>>  $entries
     */
    public static function writeOnce(array $entries): void
    {
        $known = Activity::query()->whereIn('uid', array_column($entries, 'uid'))->pluck('uid')->all();
        foreach ($entries as $entry) {
            if (! in_array($entry['uid'], $known, true)) {
                self::write($entry);
            }
        }
    }

    /** Nothing is recorded now (without())? */
    public static function paused(): bool
    {
        return self::$paused > 0;
    }

    /**
     * A change of a record, field by field, with the old and the new value.
     *
     * @param  array<string, array{0: mixed, 1: mixed}>  $changes  field => [old, new]
     */
    public static function recordChange(string $action, Model $record, array $changes, array $details = [], ?int $organisationId = null, ?int $userId = null): ?Activity
    {
        if ($changes === []) {
            return null;
        }
        $personal = EntityDefinitions::personal($record->getTable());
        foreach ($changes as $field => [$old, $new]) {
            $hide = in_array($field, $personal, true);
            $details["old.{$field}"] = $hide && filled($old) ? self::PERSONAL : $old;
            $details["new.{$field}"] = $hide && filled($new) ? self::PERSONAL : $new;
        }

        return self::record($action, $record, $details, $organisationId, $userId);
    }

    /** Nothing is recorded meanwhile: seeders, imports, repairs. */
    public static function without(callable $work): mixed
    {
        self::$paused++;
        try {
            return $work();
        } finally {
            self::$paused--;
        }
    }

    private static function write(array $entry): Activity
    {
        // One transaction: an entry never stays without its details.
        return DB::transaction(function () use ($entry) {
            $activity = Activity::query()->create(Arr::except($entry, 'metas'));
            $rows = [];
            foreach ($entry['metas'] as $key => $value) {
                $rows[] = [
                    'ref_parent' => $activity->id,
                    'meta_key' => $key,
                    'meta_value' => $value,
                    'status' => 'active',
                    'created_by' => $entry['created_by'],
                    'updated_by' => $entry['created_by'],
                    'created_at' => $entry['created_at'],
                    'updated_at' => $entry['created_at'],
                ];
            }
            if ($rows) {
                ActivityMeta::query()->insert($rows);
            }

            return $activity;
        });
    }

    /** @return array<string, string> the details as they are kept: masked, as people read them, not too long */
    private static function metas(array $details): array
    {
        $metas = [];
        foreach (LogMask::context($details) as $key => $value) {
            if ($value !== null) {
                $metas[mb_substr((string) $key, 0, 191)] = mb_substr(self::plain($value), 0, self::MAX_VALUE);
            }
        }

        return $metas;
    }

    /** A value as people read it: a list is its values, one after another. */
    private static function plain(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'Yes' : 'No',
            is_array($value) => implode(', ', array_map(self::plain(...), array_filter($value, fn ($v) => $v !== null))),
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s'),
            $value instanceof \BackedEnum => (string) $value->value,
            is_scalar($value), $value instanceof \Stringable => (string) $value,
            default => get_debug_type($value),
        };
    }

    private static function organisationOf(Model|array|null $record): ?int
    {
        if (! $record instanceof Model) {
            return null;
        }
        if (method_exists($record, 'activityOrganisationId')) {
            return $record->activityOrganisationId();
        }
        $id = $record->getAttributes()['organisation_id'] ?? null;

        return $id ? (int) $id : null;
    }

    private static function roleOf(mixed $user, ?int $userId, ?int $organisationId): string
    {
        if (! $user) {
            return $userId === null ? 'system' : 'user';
        }

        return HostAccess::roleIn($user, $organisationId);
    }

    /** app, website, host, api, job or console */
    private static function source(mixed $user): string
    {
        $app = app();
        if ($app->runningInConsole() && ! $app->runningUnitTests()) {
            return Str::contains(implode(' ', $_SERVER['argv'] ?? []), ['queue:', 'horizon']) ? 'job' : 'console';
        }
        $token = $user && method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
        // A session's stand-in token has no name.
        $name = $token instanceof Model ? (string) $token->getAttribute('name') : '';

        return match (true) {
            // The website's server signs in with a token of its own, marked "(web)".
            str_starts_with($name, 'app:') => str_ends_with($name, '(web)') ? 'website' : 'app',
            $name === 'web-app' => 'host',
            $name !== '' => 'api',
            default => request()->is('api/*') && ! request()->hasSession() ? 'api' : 'host',
        };
    }

    private static function requestId(): ?string
    {
        $id = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request()->header('X-Request-ID');

        return is_string($id) && $id !== '' ? mb_substr($id, 0, 64) : null;
    }

    /** @return array<string, string> */
    private static function device(): array
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return [];
        }

        return array_filter([
            'ip' => request()->ip(),
            'device' => mb_substr((string) request()->userAgent(), 0, 255),
        ]);
    }

    /** One entry for the pages: who, what, the record, from where, and its changes as rows. */
    public static function describe(Activity $activity): array
    {
        $metas = $activity->metas->pluck('meta_value', 'meta_key');
        $labels = EntityDefinitions::of((string) $activity->record_type)['labels'] ?? [];
        $changes = $details = [];
        foreach ($metas as $key => $value) {
            if (preg_match('/^(old|new)\.(.+)$/', $key, $m)) {
                $changes[$m[2]] ??= ['field' => $labels[$m[2]] ?? ucfirst(str_replace('_', ' ', $m[2])), 'old' => null, 'new' => null];
                $changes[$m[2]][$m[1]] = $value;
            } elseif (! in_array($key, self::DEVICE_KEYS, true)) {
                $details[ucfirst(str_replace('_', ' ', $key))] = $value;
            }
        }

        return [
            'text' => self::text($activity->action),
            'record' => EntityDefinitions::of((string) $activity->record_type)['label'] ?? $activity->record_type,
            'changes' => array_values($changes),
            'details' => $details,
            'ip' => $metas['ip'] ?? null,
            'device' => $metas['device'] ?? null,
        ];
    }
}
