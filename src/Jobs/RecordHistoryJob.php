<?php

namespace Iquesters\Foundation\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Services\BusinessEntity\BusinessEntityRecords;
use Iquesters\Foundation\Services\Entity\EntitySchemaResolver;
use Iquesters\Foundation\Services\Entity\EntityScope;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Writes the history of one save (Services\Records\RecordHistory): its entries in the activity
 * log, and the module's own history records, with the person and the time of the save. All of it or
 * nothing, and once, also when the job runs twice. A change of a history record that has a later
 * one by now is left out, see RecordHistory::change().
 *
 * In the normal queue, which every worker serves; BaseJob gives each class a queue of its own.
 * Nobody is signed in there, so it isn't limited to someone's organisations: RecordHistory checked
 * the organisation when the person saved.
 */
class RecordHistoryJob implements ShouldQueue
{
    use Loggable, Queueable;

    public int $tries = 3;

    /** @var array<int, int> seconds before the second and the third try */
    public array $backoff = [10, 60];

    /**
     * @param  list<array<string, mixed>>  $entries  made by ActivityLog::entry()
     * @param  list<array{slug: string, uid: string, new: bool, payload: array<string, mixed>}>  $records  of the module's own history
     * @param  int  $userId  who saved (Author)
     * @param  string  $at  when
     */
    public function __construct(
        public readonly array $entries,
        public readonly array $records,
        public readonly int $userId,
        public readonly string $at,
    ) {}

    public function handle(BusinessEntityRecords $business): void
    {
        DB::transaction(function () use ($business) {
            Author::during($this->userId, Carbon::parse($this->at), fn () => EntityScope::withoutActor(function () use ($business) {
                foreach ($this->records as $record) {
                    $this->write($business, $record);
                }
            }));
            ActivityLog::writeOnce($this->entries);
        });
    }

    public function failed(?\Throwable $e): void
    {
        self::logError('The history of a save was not written; queue:retry writes it later', [
            'records' => Arr::map([...$this->entries, ...$this->records], fn (array $item) => ($item['record_type'] ?? $item['slug']).'#'.($item['record_uid'] ?? $item['uid'])),
            'error' => $e?->getMessage(),
        ]);
    }

    /** @param array{slug: string, uid: string, new: bool, payload: array<string, mixed>} $record */
    private function write(BusinessEntityRecords $business, array $record): void
    {
        [, $definition] = $business->resolve($record['slug']);
        $payload = Arr::except($record['payload'], 'meta');
        $meta = (array) ($record['payload']['meta'] ?? []);

        if (! $record['new']) {
            // Tried again after a later change was written: that one stays.
            $table = $definition->root()['table'];
            $root = DB::table($table)->where('uid', $record['uid']);
            $timed = $this->schema()->hasColumn($table, 'updated_at');
            $changed = $timed ? (clone $root)->lockForUpdate()->value('updated_at') : null;
            if ($changed !== null && Carbon::parse($changed)->gt(Carbon::parse($this->at))) {
                return;
            }
            $business->update($definition, $record['uid'], $payload, $meta, trusted: true);
            // Also where only rows of a list changed: by this time an older one knows that it is.
            if ($timed) {
                $root->update(['updated_at' => $this->at] + ($this->schema()->hasColumn($table, 'updated_by') ? ['updated_by' => $this->userId] : []));
            }
        } elseif (! $business->find($definition, $record['uid'])) {
            $business->create($definition, $payload, $meta, trusted: true, uid: $record['uid']);
        }
    }

    private function schema(): EntitySchemaResolver
    {
        return app(EntitySchemaResolver::class);
    }
}
