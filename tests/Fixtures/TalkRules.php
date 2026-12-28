<?php

namespace Iquesters\Foundation\Tests\Fixtures;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Services\Records\RecordRefused;
use Iquesters\Foundation\Services\Records\RecordRules;

/**
 * Rules as a module writes them: people with the role "hall-host" press a button ("start", "later",
 * "cancel") for one talk of a hall; the code works out what is saved. Its history goes into tables
 * of its own, with one entry in its own words.
 */
class TalkRules implements RecordRules
{
    /** @var list<string> the methods, in the order they were called, with the transaction level then */
    public static array $called = [];

    private array $before = [];

    public function allows(?Authenticatable $user, string $action, ?string $uid, array $input): bool
    {
        self::$called[] = 'allows '.DB::transactionLevel();

        return $action === 'update' && $user instanceof User && $user->hasRole('hall-host');
    }

    public function prepare(string $action, ?string $uid, array $input): array
    {
        self::$called[] = 'prepare '.DB::transactionLevel();
        $talk = Talk::query()->where('uid', $input['talk'] ?? null)->lockForUpdate()->firstOrFail();
        $this->before = [$talk->id, $talk->hall_id, $talk->starts_at];

        return ['talks' => [match ($input['press']) {
            'start' => ['uid' => $talk->uid, 'status' => 'live'],
            'later' => ['uid' => $talk->uid, 'starts_at' => Carbon::parse($talk->starts_at)->addMinutes(10), 'meta' => ['planned_starts_at' => $talk->starts_at]],
            'cancel' => ['uid' => $talk->uid, 'remove' => true],
            'too late' => throw new RecordRefused('The talks changed.', 'changed', ['now' => ['Panel']]),
        }]];
    }

    public function history(string $action, object $record, RecordHistory $history): void
    {
        self::$called[] = 'history '.DB::transactionLevel();
        [$talkId, $hallId, $startsAt] = $this->before;
        $after = DB::table('talks')->where('id', $talkId)->value('starts_at');
        if ($after === null || $after === $startsAt) {
            return;
        }
        $history->say('demo.talk_moved', ['halls', $record->uid], ['minutes' => 10], 7);
        $history->record('talk-change', ['change__hall_id' => $hallId, 'change__status' => 'active', 'meta' => ['change__later' => 'move'],
            'rows' => [['talk_id' => $talkId, 'before_starts_at' => $startsAt, 'after_starts_at' => $after]]]);
    }

    public function saved(string $action, object $record): mixed
    {
        self::$called[] = 'saved '.DB::transactionLevel();

        return ['hall' => $record->uid, 'talks' => array_column($record->talks, 'status', 'title')];
    }
}
