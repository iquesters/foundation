<?php

namespace Iquesters\Foundation\Support;

use ArrayObject;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Models\MasterData;
use LogicException;

/**
 * A list of choices that lives in master data (gender, relation, meals, countries…): an admin
 * adds, renames, reorders or hides a choice in one place, and every form has it the next time
 * it is opened.
 *
 * The module that needs a list declares it with its first choices, in its service provider's
 * boot(); its seeder writes the ones that are missing (never an admin's change):
 *
 *     MasterList::define('relation', 'Relation', ['spouse' => 'Spouse', 'child' => 'Child']);
 *     MasterList::seed('relation');
 *
 * A form names the list, and it is filled in when the form is served (user-interface
 * FormSchemaOptions); the server checks the answer against the same list:
 *
 *     ['id' => 'relation', 'type' => 'select'] + MasterList::from('relation')
 *     Rule::in(MasterList::keys('relation'))
 *     MasterList::label('relation', $answer)      // also a choice that was hidden since
 *
 * Values the code itself works with (statuses) are a locked list: an admin may change their names,
 * not their keys, and can't delete one. A new table keeps the id of the row, a number; the model
 * turns it into the key and back (Casts\MasterStatus):
 *
 *     MasterList::define('entity_status', 'Status', ['active' => 'Active', …], locked: true);
 *     MasterList::id('entity_status', 'active')      // 412, for a query or many rows at once
 *     MasterList::keyOf('entity_status', 412)        // 'active'
 */
final class MasterList
{
    private const KEPT = 'foundation.master_lists';

    /** @var array<string, array{name: string, choices: array<string, string>, option: (callable(string, string): ?array)|null, locked: bool}> */
    private static array $lists = [];

    /**
     * @param  array<string, string>  $choices  key (what is saved) => label
     * @param  (callable(string, string): ?array{value: string, label: string})|null  $option  key and label as a
     *                                                                                         form's option, when that isn't simply the two
     * @param  bool  $locked  the code works with its keys: an admin changes only the names
     */
    public static function define(string $list, string $name, array $choices, ?callable $option = null, bool $locked = false): void
    {
        self::$lists[$list] = ['name' => $name, 'choices' => $choices, 'option' => $option, 'locked' => $locked];
        self::forget();
    }

    /**
     * The choices offered now, in the admin's order.
     *
     * @param  array<int, string>  $except
     * @return array<string, string> key => label
     */
    public static function choices(string $list, array $except = []): array
    {
        return array_diff_key(self::rows($list)['active'], array_flip($except));
    }

    /** @return array<int, string> what may be saved */
    public static function keys(string $list, array $except = []): array
    {
        return array_map('strval', array_keys(self::choices($list, $except)));
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(string $list, array $except = []): array
    {
        $option = self::$lists[$list]['option'] ?? null;
        $options = [];
        foreach (self::choices($list, $except) as $key => $label) {
            $made = $option ? $option((string) $key, $label) : ['value' => (string) $key, 'label' => $label];
            if ($made) {
                $options[] = $made;
            }
        }

        return $options;
    }

    /** The words of a saved answer, also when the choice is no longer offered. Unknown: the answer itself; empty: null. */
    public static function label(string $list, ?string $key): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }
        $rows = self::rows($list);

        return $rows['active'][$key] ?? $rows['hidden'][$key] ?? self::$lists[$list]['choices'][$key] ?? $key;
    }

    /** Does the list have this key: declared, or saved (also hidden or deleted)? */
    public static function has(string $list, string $key): bool
    {
        return isset(self::$lists[$list]['choices'][$key]) || isset(self::rows($list)['ids'][$key]);
    }

    /**
     * What a table saves for a key: the id of its row, also when it was hidden or deleted since.
     * A list whose seeder didn't run yet is written now.
     *
     * @throws LogicException when the list has no such key
     */
    public static function id(string $list, string $key): int
    {
        if (! isset(self::rows($list)['ids'][$key]) && isset(self::$lists[$list]['choices'][$key])) {
            self::seed($list);
        }

        return self::rows($list)['ids'][$key] ?? throw new LogicException("Master data has no \"{$key}\" in the list {$list}.");
    }

    /** @return array<int, string> every id a table may hold of this list => its key, also of rows hidden or deleted since */
    public static function savedKeys(string $list): array
    {
        return array_map('strval', self::rows($list)['keys']);
    }

    /** The key of a saved id, also of a row that was hidden or deleted since; null: not one of this list. */
    public static function keyOf(string $list, int|string|null $id): ?string
    {
        $key = self::rows($list)['keys'][(int) $id] ?? null;

        return $key === null ? null : (string) $key;
    }

    /** Is this row a list whose keys the code works with, or one of its choices? */
    public static function isLocked(MasterData $row): bool
    {
        $list = (int) $row->parent_id === 0 ? $row : $row->parent;

        return self::$lists[$list?->key]['locked'] ?? false;
    }

    /** Is this the id of a list (not of one of its choices) whose keys the code works with? */
    public static function isLockedList(int $id): bool
    {
        $list = $id ? MasterData::query()->where('parent_id', 0)->find($id) : null;

        return $list !== null && self::isLocked($list);
    }

    /**
     * For a field of a form schema: where its options come from.
     *
     * @return array{optionsFrom: array<string, mixed>}
     */
    public static function from(string $list, array $except = [], ?string $empty = null): array
    {
        return ['optionsFrom' => array_filter(
            ['master_data' => $list, 'exclude' => array_values($except), 'empty' => $empty],
            fn ($value) => $value !== null && $value !== []
        )];
    }

    /** Write the lists that are missing, and their missing choices. What an admin changed or hid stays. */
    public static function seed(string ...$lists): void
    {
        if (! Schema::hasTable('master_data')) {
            return;
        }
        ActivityLog::without(function () use ($lists) {
            foreach ($lists ?: array_keys(self::$lists) as $list) {
                ['name' => $name, 'choices' => $choices] = self::$lists[$list];
                $parent = MasterData::query()->firstOrCreate(['key' => $list, 'parent_id' => 0], ['value' => $name, 'status' => 'active'] + Author::system());
                $known = MasterData::query()->where('parent_id', $parent->id)->pluck('key')->map('strval')->all();
                $sort = (int) MasterData::query()->where('parent_id', $parent->id)->max('sort');
                $rows = [];
                foreach ($choices as $key => $label) {
                    if (! in_array((string) $key, $known, true)) {
                        $rows[] = ['key' => (string) $key, 'value' => $label, 'parent_id' => $parent->id, 'sort' => $sort += 10,
                            'status' => 'active', 'created_at' => now(), 'updated_at' => now()] + Author::system();
                    }
                }
                foreach (array_chunk($rows, 200) as $chunk) {
                    MasterData::query()->insert($chunk);
                }
            }
        });
        self::forget();
    }

    /** Read the lists again (one was changed). */
    public static function forget(): void
    {
        app()->forgetInstance(self::KEPT);
    }

    /** @return array{active: array<string, string>, hidden: array<string, string>, ids: array<string, int>, keys: array<int, string>} read once per request */
    private static function rows(string $list): array
    {
        $app = app();
        $app->scopedIf(self::KEPT, fn () => new ArrayObject);
        $kept = $app->make(self::KEPT);

        return $kept[$list] ??= self::load($list);
    }

    private static function load(string $list): array
    {
        $rows = ['active' => [], 'hidden' => [], 'ids' => [], 'keys' => []];
        try {
            $parent = DB::table('master_data')->where('key', $list)->where('parent_id', 0)->orderBy('id')->value('id');
            if ($parent) {
                $query = DB::table('master_data')->where('parent_id', $parent);
                foreach ($query->orderBy('sort')->orderBy('value')->get(['id', 'key', 'value', 'status']) as $row) {
                    // A saved id keeps its meaning, also of a deleted row; a key that is there twice: the first one made.
                    $rows['keys'][(int) $row->id] = $row->key;
                    $rows['ids'][$row->key] = min((int) $row->id, $rows['ids'][$row->key] ?? PHP_INT_MAX);
                    if ($row->status !== 'deleted') {
                        $rows[$row->status === 'active' ? 'active' : 'hidden'][$row->key] = (string) ($row->value ?: $row->key);
                    }
                }
            }
        } catch (\Throwable) {
            // Not migrated yet: the choices the module declared.
        }
        // Not in master data yet (its seeder didn't run): the list still works.
        if ($rows['active'] === [] && $rows['hidden'] === []) {
            $rows['active'] = self::$lists[$list]['choices'] ?? [];
        }

        return $rows;
    }
}
