<?php

namespace Iquesters\Foundation\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Iquesters\Foundation\Contracts\EntityScopeResolver;
use Iquesters\Foundation\Jobs\RecordHistoryJob;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Foundation\Services\BusinessEntity\BusinessEntityRecords;
use Iquesters\Foundation\Services\Entity\EntityScope;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Services\Records\RecordRulesRegistry;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Tests\Fixtures\HallRunRules;
use Iquesters\Foundation\Tests\Fixtures\TalkDemo;
use Iquesters\Foundation\Tests\Fixtures\TalkRules;
use Iquesters\Foundation\Tests\Fixtures\User;
use Iquesters\Foundation\Tests\TestCase;
use Laravel\Sanctum\Sanctum;

/** The history of a save is written by one queued job, a moment later: nobody waits for it, and none is lost. */
class RecordHistoryJobTest extends TestCase
{
    use TalkDemo;

    private const REQUEST = 'req_1798955700_oZ9e8ihy';

    private User $host;

    protected function setUp(): void
    {
        parent::setUp();
        $this->talkDemo();
        app(RecordRulesRegistry::class)->forBusinessEntity('hall-talks', TalkRules::class);
        Sanctum::actingAs($this->host = $this->makeUser('hall-host'));
        Activity::query()->delete();
        $this->travelTo('2027-01-03 05:55:00');
    }

    private function press(string $press)
    {
        return $this->withHeaders(['User-Agent' => 'Phone', 'X-Request-ID' => self::REQUEST])
            ->putJson("/api/foundation/v1/business-entity/update/hall-talks/{$this->hall}", ['press' => $press, 'talk' => $this->talks['Panel']]);
    }

    /** The queue as on the server: a table of the same database, and a worker that comes later. */
    private function useDatabaseQueue(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.queue' => 'default']);
    }

    private function work(): void
    {
        app('auth')->forgetGuards();
        Artisan::call('queue:work', ['--once' => true, '--sleep' => 0]);
    }

    public function test_a_save_puts_one_job_in_the_normal_queue_and_writes_no_history_itself(): void
    {
        $this->useDatabaseQueue();
        $this->press('later')->assertOk();

        $this->assertSame('2027-01-03 06:10:00', DB::table('talks')->where('uid', $this->talks['Panel'])->value('starts_at'));
        $this->assertSame(['default'], DB::table('jobs')->pluck('queue')->all());
        $this->assertStringContainsString('RecordHistoryJob', DB::table('jobs')->value('payload'));
        $this->assertDatabaseCount('activities', 0);
        $this->assertDatabaseCount('talk_changes', 0);
    }

    public function test_the_job_goes_in_with_the_save_or_not_at_all(): void
    {
        $this->useDatabaseQueue();
        $this->press('too late')->assertStatus(409);
        $this->assertDatabaseCount('jobs', 0);

        // Saved, but what is around it fails: neither the save nor its job stays.
        try {
            DB::transaction(function () {
                app(BusinessEntityRecords::class)->save('hall-talks', $this->hall, ['talks' => [['uid' => $this->talks['Panel'], 'status' => 'live']]]);
                $this->assertDatabaseCount('jobs', 1);
                throw new \DomainException('stop');
            });
        } catch (\DomainException) {
        }
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame('planned', $this->talk('Panel')->status);

        // Nothing changed: no job.
        app(BusinessEntityRecords::class)->save('hall-talks', $this->hall, ['talks' => [['uid' => $this->talks['Panel'], 'status' => 'planned']]]);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_the_worker_writes_who_when_and_from_where_of_the_save(): void
    {
        $this->useDatabaseQueue();
        $this->press('later')->assertOk();
        $this->travelTo('2027-01-03 09:00:00');
        $this->work();

        $entry = Activity::query()->with('metas')->sole();
        $this->assertSame(
            ['demo.talk_moved', $this->host->id, 'halls', $this->hall, 7, self::REQUEST, $this->host->id, '2027-01-03 05:55:00'],
            [$entry->action, (int) $entry->user_id, $entry->record_type, $entry->record_uid, (int) $entry->organisation_id, $entry->request_id, (int) $entry->created_by, (string) $entry->created_at]
        );
        $this->assertSame(['10', 'Phone'], [$entry->getMeta('minutes'), $entry->getMeta('device')]);
        $this->assertNotNull($entry->getMeta('ip'));

        // The module's own history: by the same person, at the time of the press, without an entry of its own.
        $change = DB::table('talk_changes')->sole();
        $this->assertSame([$this->host->id, $this->host->id, '2027-01-03 05:55:00'], [(int) $change->created_by, (int) $change->updated_by, $change->created_at]);
        $this->assertSame(MasterList::id('entity_status', 'active'), (int) $change->status);
        $this->assertDatabaseHas('talk_change_metas', ['ref_parent' => $change->id, 'meta_key' => 'later', 'meta_value' => 'move', 'created_by' => $this->host->id]);
        $this->assertDatabaseHas('talk_change_rows', ['change_id' => $change->id, 'before_starts_at' => '2027-01-03 06:00:00', 'after_starts_at' => '2027-01-03 06:10:00', 'created_by' => $this->host->id]);
        $this->assertSame([0, 0], [DB::table('jobs')->count(), DB::table('failed_jobs')->count()]);
        $this->assertSame(Author::SYSTEM, Author::current());
    }

    public function test_run_twice_it_writes_once(): void
    {
        Queue::fake();
        $this->press('later')->assertOk();
        $job = Queue::pushed(RecordHistoryJob::class)->sole();

        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        $this->assertDatabaseCount('activities', 1);
        $this->assertDatabaseCount('talk_changes', 1);
        $this->assertDatabaseCount('talk_change_rows', 1);
    }

    public function test_no_value_about_a_person_gets_into_the_queue(): void
    {
        Queue::fake();
        app(BusinessEntityRecords::class)->save('hall-talks', $this->hall, ['talks' => [
            ['uid' => $this->talks['Panel'], 'speaker' => 'Rahul Sen', 'title' => 'Ask rahul@example.com', 'meta' => ['contact' => 'Rahul at the desk']],
        ]]);

        $job = serialize(Queue::pushed(RecordHistoryJob::class)->sole());
        $this->assertStringContainsString('new.speaker', $job);
        foreach (['Rahul', 'Asha', 'rahul@example.com'] as $personal) {
            $this->assertStringNotContainsString($personal, $job);
        }
    }

    public function test_a_history_that_is_there_already_can_be_changed(): void
    {
        $this->press('later')->assertOk(); // the sync queue of the tests: written after the commit
        $change = DB::table('talk_changes')->sole();

        $history = new RecordHistory;
        $history->change('talk-change', $change->uid, ['change__status' => 'inactive']);
        $history->queue();
        $this->assertSame(MasterList::id('entity_status', 'inactive'), (int) DB::table('talk_changes')->sole()->status);

        // An older change that is tried again after it: the later one stays. A newer one is written.
        $status = function (string $at) use ($change): int {
            $job = new RecordHistoryJob([], [['slug' => 'talk-change', 'uid' => $change->uid, 'new' => false, 'payload' => ['change__status' => 'active']]], $this->host->id, $at);
            app()->call([$job, 'handle']);

            return (int) DB::table('talk_changes')->sole()->status;
        };
        $this->assertSame(MasterList::id('entity_status', 'inactive'), $status(now()->subMinute()->toDateTimeString()));
        $this->assertSame(MasterList::id('entity_status', 'active'), $status(now()->addMinute()->toDateTimeString()));
    }

    public function test_the_last_change_also_wins_where_only_rows_of_a_list_changed(): void
    {
        $this->press('later')->assertOk();
        $change = DB::table('talk_changes')->sole();
        $row = DB::table('talk_change_rows')->sole();
        $by = $this->makeUser('second-host');
        $write = function (string $after, string $at) use ($change, $row, $by): string {
            $rows = [['id' => $row->id, 'talk_id' => $row->talk_id, 'after_starts_at' => $after]];
            app()->call([new RecordHistoryJob([], [['slug' => 'talk-change', 'uid' => $change->uid, 'new' => false, 'payload' => ['rows' => $rows]]], $by->id, $at), 'handle']);

            return DB::table('talk_change_rows')->sole()->after_starts_at;
        };

        $this->assertSame('2027-01-03 08:00:00', $write('2027-01-03 08:00:00', '2027-01-03 05:57:00'));
        // One of a minute before, tried again after it.
        $this->assertSame('2027-01-03 08:00:00', $write('2027-01-03 07:00:00', '2027-01-03 05:56:00'));
        $saved = DB::table('talk_changes')->sole();
        $this->assertSame(['2027-01-03 05:57:00', $by->id], [$saved->updated_at, (int) $saved->updated_by]);
        $this->assertSame('2027-01-03 09:00:00', $write('2027-01-03 09:00:00', '2027-01-03 05:58:00'));
    }

    /** As in iquesters/organisation: a signed-in person has organisation 7, and nobody has none. */
    private function organisationSeven(): void
    {
        $this->app->instance('organisation-seven', new class implements EntityScopeResolver
        {
            public function resolveAllowedIds(string $column): ?array
            {
                return auth()->check() ? [7] : [];
            }
        });
        $this->app->tag('organisation-seven', 'entity-scope-resolvers');
    }

    private function assertScoped(): void
    {
        $this->assertThrows(fn () => app(EntityScope::class)->assertWritePayloadInScope(['organisation_id' => 7]), \InvalidArgumentException::class);
    }

    public function test_the_worker_writes_the_history_of_an_organisation_with_nobody_signed_in(): void
    {
        $this->useDatabaseQueue();
        $this->organisationSeven();
        $history = new RecordHistory;
        $uid = $history->record('hall-run', ['run__organisation_id' => 7, 'run__status' => 'active']);
        $history->change('hall-run', $uid, ['run__status' => 'inactive']);
        $history->queue();
        $this->work();

        $this->assertDatabaseHas('hall_runs', ['uid' => $uid, 'organisation_id' => 7, 'status' => MasterList::id('entity_status', 'inactive'), 'created_by' => $this->host->id]);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertScoped(); // only while the job runs

        // Also after one that fails.
        $broken = new RecordHistoryJob([], [['slug' => 'gone', 'uid' => $uid, 'new' => true, 'payload' => []]], $this->host->id, '2027-01-03 05:55:00');
        $this->assertThrows(fn () => app()->call([$broken, 'handle']), \RuntimeException::class, 'Business entity gone not found');
        $this->assertScoped();
    }

    public function test_a_modules_rules_open_the_one_organisation_they_name_and_only_for_that_save(): void
    {
        $this->organisationSeven();
        $run = fn (int $organisation) => EntityScope::withoutActor(fn () => app(BusinessEntityRecords::class)->save('hall-run', null, ['run__organisation_id' => $organisation, 'run__status' => 'active'])->uid);
        [$eight, $nine] = [$run(8), $run(9)];
        $save = fn (string $uid, array $input = ['run__status' => 'inactive']) => $this->putJson('/api/foundation/v1/business-entity/update/hall-run/'.$uid, $input);
        app(RecordRulesRegistry::class)->forBusinessEntity('hall-run', HallRunRules::class);

        // The rules say yes, but name no organisation: only the person's own.
        HallRunRules::$organisation = null;
        $save($eight)->assertNotFound();
        HallRunRules::$organisation = 8;
        $save($eight)->assertOk();
        $save($nine)->assertNotFound();
        $this->assertGreaterThanOrEqual(400, $save($eight, ['run__organisation_id' => 9])->getStatusCode());
        $inactive = MasterList::id('entity_status', 'inactive');
        $this->assertDatabaseHas('hall_runs', ['uid' => $eight, 'organisation_id' => 8, 'status' => $inactive]);
        $this->assertDatabaseMissing('hall_runs', ['uid' => $nine, 'status' => $inactive]);
        // Closed again after the save, also after one that was refused.
        $this->assertSame([7], app(EntityScope::class)->allowedIds('organisation_id'));
    }

    public function test_a_save_within_such_a_save_has_the_organisation_open_too(): void
    {
        $this->organisationSeven();
        $records = app(BusinessEntityRecords::class);
        $run = fn (int $organisation) => EntityScope::withoutActor(fn () => $records->save('hall-run', null, ['run__organisation_id' => $organisation, 'run__status' => 'active'])->uid);
        [$eight, $other, $nine] = [$run(8), $run(8), $run(9)];
        app(RecordRulesRegistry::class)->forBusinessEntity('hall-run', HallRunRules::class);
        HallRunRules::$organisation = 8;
        $put = fn () => $this->putJson('/api/foundation/v1/business-entity/update/hall-run/'.$eight, ['run__status' => 'inactive']);
        $inactive = MasterList::id('entity_status', 'inactive');

        try {
            // By the module's own code, without rules: of the same organisation.
            HallRunRules::$within = fn () => $records->save('hall-run', $other, ['run__status' => 'inactive']);
            $put()->assertOk();
            $this->assertDatabaseHas('hall_runs', ['uid' => $other, 'status' => $inactive]);
            // Not of a third one: refused, and the outer save with it.
            DB::table('hall_runs')->where('uid', $eight)->update(['status' => MasterList::id('entity_status', 'active')]);
            HallRunRules::$within = fn () => $records->save('hall-run', $nine, ['run__status' => 'inactive']);
            $this->assertGreaterThanOrEqual(400, $put()->getStatusCode());
            $this->assertDatabaseMissing('hall_runs', ['uid' => $nine, 'status' => $inactive]);
            $this->assertDatabaseMissing('hall_runs', ['uid' => $eight, 'status' => $inactive]);
        } finally {
            HallRunRules::$within = null;
        }
        $this->assertSame([7], app(EntityScope::class)->allowedIds('organisation_id'));
    }

    public function test_the_organisation_of_a_history_is_checked_while_the_person_is_signed_in(): void
    {
        $this->organisationSeven();
        $words = 'You do not have access to the specified organisation_id.';
        $history = new RecordHistory;
        $this->assertThrows(fn () => $history->record('hall-run', ['run__organisation_id' => 8]), \InvalidArgumentException::class, $words);
        $this->assertThrows(fn () => $history->record('hall-run', ['runs' => [['organisation_id' => 7], ['organisation_id' => 8]]]), \InvalidArgumentException::class, $words);
        $this->assertThrows(fn () => $history->change('hall-run', 'x', ['run__organisation_id' => 8]), \InvalidArgumentException::class, $words);

        // The system itself (a command, a payment that comes in): any organisation.
        app('auth')->forgetGuards();
        $uid = $history->record('hall-run', ['run__organisation_id' => 8, 'run__status' => 'active']);
        $history->queue();
        $this->assertDatabaseHas('hall_runs', ['uid' => $uid, 'organisation_id' => 8, 'created_by' => Author::SYSTEM]);
    }

    public function test_history_that_cannot_be_queued_or_written_never_breaks_the_save(): void
    {
        DB::table('business_entities')->where('slug', 'talk-change')->update(['status' => 'deleted']);
        $this->press('later')->assertOk();

        $this->assertSame('2027-01-03 06:10:00', DB::table('talks')->where('uid', $this->talks['Panel'])->value('starts_at'));
        $this->assertDatabaseCount('activities', 0); // all of a job or nothing
    }
}
