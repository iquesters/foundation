<?php

namespace Iquesters\Foundation\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Who made or last changed a row (created_by, updated_by), in every module:
 *
 *   a user's id   that person
 *   0             the system: a seeder, a job, a visitor who isn't signed in, an online payment
 *   empty         our code forgot to say who: a mistake to fix
 *
 * The id of someone whose account is no longer in the database stays as it is: shown as Anonymous.
 *
 * Models get 0 by themselves when nobody is signed in. Someone is signed in but the system does
 * it (their page finds an unpaid booking out of time): the code writes Author::SYSTEM itself.
 * Rows written without a model (DB::table) always say it: + Author::system(). So do seeders and
 * what they call, also with a model: Laravel's DatabaseSeeder turns model events off.
 *
 * The columns are nullable with no default and no foreign key (Database\SchemaHardening::authors):
 * the database never fills in 0, and there is no user 0.
 */
final class Author
{
    public const SYSTEM = 0;

    /** @var array<string, true> tables whose author columns have no foreign key */
    private static array $free = [];

    /** Shown for 0. */
    public const SYSTEM_NAME = 'System';

    /** Shown for a person who is no longer in the database. */
    public const ANONYMOUS_NAME = 'Anonymous';

    /** Shown for an empty one. */
    public const UNKNOWN_NAME = 'Not recorded';

    /** @var array{0: int, 1: CarbonInterface}|null who and when, while during() runs */
    private static ?array $during = null;

    /** The person signed in, or the system. */
    public static function current(): int
    {
        return self::$during[0] ?? (int) (auth()->id() ?? self::SYSTEM);
    }

    /** When a row is made or changed: now, or the time given to during(). */
    public static function time(): CarbonInterface
    {
        return self::$during[1] ?? now();
    }

    /** What $work saves was done by this person at that time: a job that writes it afterwards. */
    public static function during(int $userId, CarbonInterface $at, callable $work): mixed
    {
        $before = self::$during;
        self::$during = [$userId, $at];
        try {
            return $work();
        } finally {
            self::$during = $before;
        }
    }

    /** The name to show for an id: the person's, or what is known without one. */
    public static function name(int|string|null $id, ?string $name): string
    {
        return $name ?? match (true) {
            $id === null => self::UNKNOWN_NAME,
            (int) $id === self::SYSTEM => self::SYSTEM_NAME,
            default => self::ANONYMOUS_NAME,
        };
    }

    /** @return array{created_by: int, updated_by: int} for a row the system writes */
    public static function system(): array
    {
        return ['created_by' => self::SYSTEM, 'updated_by' => self::SYSTEM];
    }

    /**
     * The same for DB::table on another module's table: empty where its own update hasn't run yet.
     *
     * @return array{created_by: ?int, updated_by: ?int}
     */
    public static function systemFor(string $table): array
    {
        return array_map(
            fn (string $column) => self::tiedToUsers(DB::connection(), $table, $column) ? null : self::SYSTEM,
            ['created_by' => 'created_by', 'updated_by' => 'updated_by'],
        );
    }

    /** Before a module's model is saved: 0 where nobody is signed in; otherwise as the code left it. */
    public static function fill(Model $model): void
    {
        if (! str_starts_with($model::class, 'Iquesters\\')) {
            return;
        }
        $missing = array_filter(['created_by', 'updated_by'], function (string $column) use ($model) {
            if ($model->getAttribute($column) !== null || ! ($model->exists || in_array($column, $model->getFillable(), true))) {
                return false;
            }

            // A row that is there already: only what this save itself emptied.
            return ! $model->exists || $model->isDirty($column);
        });
        if ($missing && auth()->id() === null) {
            foreach ($missing as $column) {
                if (! self::tiedToUsers($model->getConnection(), $model->getTable(), $column)) {
                    $model->setAttribute($column, self::SYSTEM);
                }
            }
        }
    }

    /** A module whose own update hasn't run yet: a foreign key there refuses 0, so it stays empty as before. */
    private static function tiedToUsers(Connection $connection, string $table, string $column): bool
    {
        $key = $connection->getDatabaseName().'.'.$table;
        if (isset(self::$free[$key])) {
            return false;
        }
        $tied = array_merge([], ...array_column($connection->getSchemaBuilder()->getForeignKeys($table), 'columns'));
        // Only a table that is free is remembered: the update may run in this same process.
        if (! array_intersect(['created_by', 'updated_by'], $tied)) {
            self::$free[$key] = true;
        }

        return in_array($column, $tied, true);
    }
}
