<?php

namespace Iquesters\Foundation\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Uid\Ulid;

/**
 * Record ids (`uid`): UUIDv7, the standard time-ordered UUID (RFC 9562), e.g.
 * `019b0a6e-4c3f-7d2a-9b1e-5f0c2d8a7e61`. Before, they were ULIDs (26 characters,
 * e.g. `01M987GVCTSJ0C3HXQ4JJ1P48R`).
 *
 * An old ULID becomes a UUIDv7 by one fixed rule (fromLegacy()): the same 128 bits, with the
 * version (7) and variant bits set. Its time stays first, so the order by time is unchanged,
 * and the same ULID always gives the same UUID, so a link, a QR code or a reference saved
 * anywhere can be converted without a lookup. Each module's upgrade migration converts its
 * rows that way and keeps the old value in `legacy_uid` (see UidUpgrade).
 *
 * Old links keep working: a module that has moved over says so (acceptLegacyFor()), and the
 * ConvertLegacyUids middleware turns old ULIDs in its addresses into the new uids.
 */
final class Uid
{
    /** For routes: `->where('uid', Uid::PATTERN)`. A UUID, or an old ULID (converted by ConvertLegacyUids). */
    public const PATTERN = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}|[0-7][0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{25}';

    /** The length of a uid column (`char(36)`). */
    public const LENGTH = 36;

    /** The length of an old ULID (`legacy_uid`). */
    public const LEGACY_LENGTH = 26;

    /** @var array<string, string|null> Namespaces whose routes take old ULIDs => the migration that moved them (see acceptLegacyFor()). */
    private static array $legacyNamespaces = [];

    /** @var array<string, true> "table.column" known to hold a UUID (see makeFor()). */
    private static array $wide = [];

    /** A new uid: a UUIDv7, lower case. */
    public static function make(): string
    {
        return strtolower((string) Str::uuid7());
    }

    /**
     * A new uid for a row of a table that another module owns (e.g. an entity's table, or
     * user-interface's table_schemas written by a seeder here): a UUIDv7, or a ULID while that
     * table's uid column is still 26 wide (its module not moved over yet).
     */
    public static function makeFor(string $table, string $column = 'uid'): string
    {
        $key = $table.'.'.$column;
        if (isset(self::$wide[$key])) {
            return self::make();
        }
        try {
            $info = collect(Schema::getColumns($table))->firstWhere('name', $column);
        } catch (\Throwable) {
            $info = null; // No database: a UUID.
        }
        // Only "wide enough" is remembered: a narrow column is widened by its module's migration,
        // maybe later in this same process (`migrate`, a queue worker).
        if ($info && preg_match('/\((\d+)\)/', (string) ($info['type'] ?? ''), $m) && (int) $m[1] < self::LENGTH) {
            return (string) Str::ulid();
        }
        if ($info) {
            self::$wide[$key] = true;
        }

        return self::make();
    }

    /** A UUID in the usual 8-4-4-4-12 form (any version, either case). */
    public static function isUuid(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
    }

    /** An old ULID (26 Crockford base32 characters, either case). */
    public static function isLegacy(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/i', $value) === 1;
    }

    /** A uid in either form. */
    public static function is(mixed $value): bool
    {
        return self::isUuid($value) || self::isLegacy($value);
    }

    /**
     * The UUIDv7 an old ULID became: its 128 bits with the version set to 7 and the RFC 9562
     * variant, so the time (the first 48 bits) is kept.
     */
    public static function fromLegacy(string $ulid): string
    {
        $bytes = Ulid::fromString(strtoupper($ulid))->toBinary();
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x70);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }

    /**
     * The uid to look up: an old ULID becomes its UUID, a UUID is lower-cased, anything else
     * is given back as it is (e.g. a slug).
     */
    public static function normalize(mixed $value): mixed
    {
        if (self::isLegacy($value)) {
            return self::fromLegacy($value);
        }

        return self::isUuid($value) ? strtolower($value) : $value;
    }

    /**
     * A module whose uids are UUIDs now (its upgrade migration converts its rows): old ULIDs
     * in the addresses of its routes (controllers under this namespace, or this one controller
     * class) are converted by
     * ConvertLegacyUids. Called from the module's service provider, e.g.
     * `Uid::acceptLegacyFor('Iquesters\\Event\\', '2026_12_09_000002_event_uids_to_uuid7')`. A module that
     * hasn't moved over keeps its ULIDs and is left alone.
     *
     * $migration: the module's upgrade migration. Old ULIDs are converted only while it has run:
     * not before (the code is out, `migrate` not run yet) and not after it was rolled back (its
     * down() put the ULIDs back), when a converted address would find nothing.
     */
    public static function acceptLegacyFor(string $namespace, ?string $migration = null): void
    {
        self::$legacyNamespaces[trim($namespace, '\\').'\\'] = $migration;
    }

    /** Whether a route's controller belongs to a module that converts old ULIDs (now). */
    public static function acceptsLegacy(?string $controller): bool
    {
        if (! $controller) {
            return false;
        }
        $controller = ltrim($controller, '\\');
        foreach (self::$legacyNamespaces as $namespace => $migration) {
            // A namespace (every controller under it), or one controller class.
            if (str_starts_with($controller, $namespace) || $controller.'\\' === $namespace) {
                return $migration === null || self::hasRun($migration);
            }
        }

        return false;
    }

    /** Whether this migration has run (it is in the migrations table). */
    private static function hasRun(string $migration): bool
    {
        $config = config('database.migrations');
        $table = is_array($config) ? ($config['table'] ?? 'migrations') : ($config ?: 'migrations');
        try {
            return DB::table($table)->where('migration', $migration)->exists();
        } catch (\Throwable) {
            return false; // no database or no migrations table: nothing was moved
        }
    }
}
