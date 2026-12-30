<?php

namespace Iquesters\Foundation\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Database\Seeders\BaseSeeder;
use Iquesters\Foundation\Events\BusinessEntityRecordSaved;
use Iquesters\Foundation\Jobs\RecordHistoryJob;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Foundation\Services\BusinessEntity\BusinessEntityRecords;
use Iquesters\Foundation\Services\BusinessEntity\BusinessEntityService;
use Iquesters\Foundation\Services\Records\RecordRulesRegistry;
use Iquesters\Foundation\Support\BusinessEntity\BusinessEntityDefinitionValidator;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Tests\Fixtures\BusinessDemo;
use Iquesters\Foundation\Tests\Fixtures\HallKeeperRules;
use Iquesters\Foundation\Tests\Fixtures\HallNameRules;
use Iquesters\Foundation\Tests\Fixtures\TalkDemo;
use Iquesters\Foundation\Tests\Fixtures\TalkRules;
use Iquesters\Foundation\Tests\Fixtures\User;
use Iquesters\Foundation\Tests\TestCase;
use Laravel\Sanctum\Sanctum;

/** Saving by a module's own rules, statuses from master data, and what the activity log says of a save. */
class RecordRulesTest extends TestCase
{
    use BusinessDemo;
    use TalkDemo;

    private const API = '/api/foundation/v1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->talkDemo();
        TalkRules::$called = [];
        Activity::query()->delete();
    }

    private function actAs(string $role): User
    {
        $user = $this->makeUser($role);
        Sanctum::actingAs($user);

        return $user;
    }

    private function press(string $press, string $talk = 'Panel')
    {
        return $this->putJson(self::API."/business-entity/update/hall-talks/{$this->hall}", ['press' => $press, 'talk' => $this->talks[$talk]]);
    }

    /** @return list<array{0: string, 1: string, 2: array<string, array{0: mixed, 1: mixed}>}> action, table, field => [old, new] */
    private function log(): array
    {
        return Activity::query()->with('metas')->orderBy('id')->get()->map(fn (Activity $a) => [
            $a->action, $a->record_type,
            array_map(fn (array $c) => [$c['old'], $c['new']], array_column(ActivityLog::describe($a)['changes'], null, 'field')),
        ])->all();
    }

    public function test_a_modules_rules_open_a_closed_table_only_for_what_they_allow(): void
    {
        $level = DB::transactionLevel();
        $this->actAs('hall-host');
        $this->press('start')->assertForbidden(); // no rules yet: only who may write the tables

        app(RecordRulesRegistry::class)->forBusinessEntity('hall-talks', TalkRules::class);
        $this->press('start')->assertOk()
            ->assertJsonPath('response_schema.data', ['hall' => $this->hall, 'talks' => ['Welcome' => 'planned', 'Panel' => 'live']]);
        $this->assertSame(['allows '.$level, 'prepare '.($level + 1), 'history '.($level + 1), 'saved '.$level], TalkRules::$called);
        $this->assertSame(['live', 'planned'], [$this->talk('Panel')->status, $this->talk('Welcome')->status]);

        // Only what they allow, and only writing: reading needs its normal permission.
        $this->deleteJson(self::API."/business-entity/delete/hall-talks/{$this->hall}")->assertNotFound();
        $this->getJson(self::API."/business-entity/show/hall-talks/{$this->hall}")->assertForbidden();
        $this->actAs('user');
        $this->press('start', 'Welcome')->assertNotFound();
        $this->assertSame('planned', $this->talk('Welcome')->status);
        $this->actAs('super-admin');
        $this->getJson(self::API."/business-entity/show/hall-talks/{$this->hall}")->assertOk();
    }

    public function test_a_refused_save_writes_nothing_and_says_why(): void
    {
        app(RecordRulesRegistry::class)->forBusinessEntity('hall-talks', TalkRules::class);
        $this->actAs('hall-host');

        $this->press('too late')->assertStatus(409)
            ->assertJsonPath('response_schema.errors', ['code' => 'changed', 'now' => ['Panel']]);
        $this->assertStringContainsString('The talks changed.', $this->press('too late')->getContent());

        $this->assertSame('planned', $this->talk('Panel')->status);
        $this->assertSame([], $this->log());
        $this->assertSame(['allows', 'prepare', 'allows', 'prepare'], array_map(fn (string $c) => strtok($c, ' '), TalkRules::$called));
    }

    public function test_one_table_of_the_entity_api_can_have_rules_too(): void
    {
        app(RecordRulesRegistry::class)->forTable('halls', HallNameRules::class);
        $this->actAs('hall-host');

        // What was sent is not what is saved, and the answer is the rules' own.
        $this->putJson(self::API."/entity/update/halls/{$this->hall}", ['letter' => 'B', 'name' => 'Mine'])
            ->assertOk()->assertJsonPath('response_schema.data', ['name' => 'Hall B']);
        $this->assertDatabaseHas('halls', ['uid' => $this->hall, 'name' => 'Hall B']);
        $this->assertSame([['foundation.record_changed', 'halls', ['Name' => ['Main hall', 'Hall B']]]], $this->log());

        $this->postJson(self::API.'/entity/store/halls', ['name' => 'Another'])->assertNotFound();
        $this->putJson(self::API."/entity/update/talks/{$this->talks['Panel']}", ['title' => 'Mine'])->assertForbidden();
        $this->getJson(self::API.'/entity/list/halls')->assertForbidden();
    }

    public function test_rules_may_give_the_message_people_read(): void
    {
        $this->actAs('hall-host');
        $registry = app(RecordRulesRegistry::class);
        $hall = self::API."/entity/update/halls/{$this->hall}";

        // Rules that give only data: the usual message.
        $registry->forTable('halls', HallNameRules::class);
        $this->putJson($hall, ['letter' => 'B'])->assertOk()->assertJsonPath('message', 'Record updated successfully');

        $registry->forTable('halls', HallKeeperRules::class);
        $this->putJson($hall, ['name' => 'Hall C'])->assertOk()
            ->assertJsonPath('message', 'Hall C: update done.')->assertJsonPath('response_schema.data', ['uid' => $this->hall]);
        $this->postJson(self::API.'/entity/store/halls', ['name' => 'Hall D'])->assertCreated()->assertJsonPath('message', 'Hall D: create done.');

        $registry->forBusinessEntity('hall-talks', HallKeeperRules::class);
        $this->putJson(self::API."/business-entity/update/hall-talks/{$this->hall}", ['talks' => []])->assertOk()
            ->assertJsonPath('message', 'Hall C: update done.')->assertJsonPath('response_schema.data', ['uid' => $this->hall]);
    }

    public function test_rules_may_delete_a_row_of_a_table_without_a_status(): void
    {
        DB::table('entities')->where('table_name', 'halls')->update(['api_writes' => true]);
        $delete = self::API."/entity/delete/halls/{$this->hall}";

        // Without rules it stays refused, also for who may delete there.
        $this->actAs('super-admin');
        $this->deleteJson($delete)->assertStatus(400);
        $this->assertDatabaseHas('halls', ['uid' => $this->hall]);

        app(RecordRulesRegistry::class)->forTable('halls', HallKeeperRules::class);
        $this->actAs('user');
        $this->deleteJson($delete)->assertNotFound();
        $this->actAs('hall-host');
        DB::table('halls')->where('uid', $this->hall)->update(['name' => 'Kept']);
        $this->deleteJson($delete)->assertStatus(409);
        $this->assertDatabaseHas('halls', ['uid' => $this->hall]);
        $this->assertSame([], $this->log());

        DB::table('halls')->where('uid', $this->hall)->update(['name' => 'Main hall']);
        $this->deleteJson($delete)->assertOk()->assertJsonPath('message', 'Main hall: delete done.');
        $this->assertDatabaseMissing('halls', ['uid' => $this->hall]);
        $this->assertSame([['foundation.record_deleted', 'halls', []]], $this->log());
        $this->deleteJson($delete)->assertNotFound();
    }

    public function test_only_the_rows_sent_are_touched_and_one_can_be_taken_away(): void
    {
        $records = app(BusinessEntityRecords::class);
        $saved = $records->save('hall-talks', $this->hall, ['talks' => [
            ['uid' => $this->talks['Panel'], 'status' => 'live'],
            ['title' => 'Quiz', 'status' => 'planned'],
        ]]);
        $this->assertSame(['Welcome' => 'planned', 'Panel' => 'live', 'Quiz' => 'planned'], array_column($saved->talks, 'status', 'title'));

        // The status list of a talk has no "deleted": the row goes, with its metas.
        $this->talk('Panel')->setMeta('contact', 'office');
        $saved = $records->save('hall-talks', $this->hall, ['talks' => [['uid' => $this->talks['Panel'], 'remove' => true], ['title' => 'Never saved', 'remove' => true]]]);
        $this->assertSame(['Welcome', 'Quiz'], array_column($saved->talks, 'title'));
        $this->assertNull($this->talk('Panel'));
        $this->assertDatabaseCount('talk_metas', 0);
        $this->assertSame(['foundation.record_changed', 'foundation.record_created', 'foundation.record_deleted'],
            array_values(array_filter(array_column($this->log(), 0), fn (string $a) => str_starts_with($a, 'foundation.'))));

        // A list without "rows": the rows sent replace the others; its status has "deleted", kept as its id.
        $change = $records->save('talk-change', null, ['change__hall_id' => $this->talk('Welcome')->hall_id, 'change__status' => 'active', 'rows' => [['talk_id' => $this->talk('Welcome')->id]]]);
        $records->save('talk-change', $change->uid, ['rows' => []]);
        $this->assertDatabaseHas('talk_change_rows', ['status' => MasterList::id('entity_status', 'deleted')]);
        $this->assertSame([], $records->save('talk-change', $change->uid, ['meta' => ['change__later' => 'keep']])->rows);
    }

    public function test_a_status_goes_in_and_out_as_its_word_never_as_its_id(): void
    {
        DB::table('entities')->where('table_name', 'talks')->update(['api_writes' => true]);
        $this->actAs('super-admin');
        $panel = self::API."/entity/update/talks/{$this->talks['Panel']}";

        $this->putJson($panel, ['status' => 'live', 'meta' => ['planned_starts_at' => '2027-01-03 06:00:00']])->assertOk()
            ->assertJsonPath('response_schema.data.status', 'live')->assertJsonPath('response_schema.data.meta.0.status', 'active');
        $this->putJson($panel, ['status' => 'sleeping'])->assertStatus(422);
        $this->putJson($panel, ['status' => (string) MasterList::id('talk_status', 'planned')])->assertStatus(422);
        $this->getJson(self::API."/entity/show/talks/{$this->talks['Panel']}")->assertJsonPath('response_schema.data.status', 'live');

        $titles = fn (string $filter) => $this->getJson(self::API."/entity/list/talks?{$filter}")->assertOk()->json('response_schema.data.*.title');
        $this->assertSame(['Panel'], $titles('status=live'));
        $this->assertSame(['Welcome'], $titles('status[neq]=live'));
        $this->assertSame(['Welcome', 'Panel'], $titles('status[in]=live,planned'));
        $this->assertSame([], $titles('status=sleeping'));
        // Part of the word: of the key, never of the id in the table.
        $this->assertSame(['Panel'], $titles('status[like]=IV'));
        $this->assertSame(['Panel'], $titles('status[starts]=li'));
        $this->assertSame(['Welcome'], $titles('status[ends]=ned'));
        $this->assertSame([], $titles('status[starts]=ive'));
        $this->assertSame([], $titles('status[like]='.MasterList::id('talk_status', 'live')));

        // Without a list in its definition a status is the system's, as before.
        $this->registerDemoEntities();
        $uid = $this->postJson(self::API.'/entity/store/customers', ['name' => 'Asha', 'status' => 'deleted'])->assertCreated()->json('response_schema.data.uid');
        $this->assertDatabaseHas('customers', ['uid' => $uid, 'status' => 'active']);
    }

    public function test_deleted_is_not_a_status_to_save_but_an_action(): void
    {
        DB::table('entities')->whereIn('table_name', ['talks', 'talk_changes', 'talk_change_rows', 'halls'])->update(['api_writes' => true]);
        $this->actAs('super-admin');
        $hallId = $this->talk('Panel')->hall_id;
        $words = 'A record is deleted with the delete action, not by its status.';
        $changes = self::API.'/business-entity/%s/talk-change';

        $uid = $this->postJson(sprintf($changes, 'store'), ['change__hall_id' => $hallId, 'change__status' => 'active'])->assertCreated()->json('response_schema.data.uid');
        $this->putJson(sprintf($changes, 'update')."/{$uid}", ['change__status' => 'deleted'])->assertStatus(422)
            ->assertJsonPath('response_schema.errors', ['change__status' => [$words]]);
        $this->postJson(sprintf($changes, 'store'), ['change__hall_id' => $hallId, 'change__status' => 'deleted'])->assertStatus(422)
            ->assertJsonPath('response_schema.errors', ['change__status' => [$words]]);
        $this->putJson(self::API."/entity/update/talk_changes/{$uid}", ['status' => 'deleted'])->assertStatus(422)
            ->assertJsonPath('response_schema.errors', ['status' => [$words]]);
        // A row of a list, and a list that has no "deleted".
        $this->putJson(self::API."/business-entity/update/hall-talks/{$this->hall}", ['talks' => [['uid' => $this->talks['Panel'], 'status' => 'deleted']]])->assertStatus(422)
            ->assertJsonPath('response_schema.errors', ['talks' => ['Row 1: '.$words]]);

        // A module's own code, and the job that writes a history, hear the same.
        $this->assertThrows(fn () => app(BusinessEntityRecords::class)->save('talk-change', $uid, ['change__status' => 'deleted']), ValidationException::class, $words);
        $job = new RecordHistoryJob([], [['slug' => 'talk-change', 'uid' => $uid, 'new' => false, 'payload' => ['change__status' => 'deleted']]], 0, '2027-01-03 05:55:00');
        $this->assertThrows(fn () => app()->call([$job, 'handle']), ValidationException::class, $words);
        $this->assertSame([MasterList::id('entity_status', 'active')], DB::table('talk_changes')->pluck('status')->map('intval')->all());

        $this->deleteJson(sprintf($changes, 'delete')."/{$uid}")->assertOk();
        $this->assertDatabaseHas('talk_changes', ['uid' => $uid, 'status' => MasterList::id('entity_status', 'deleted')]);
    }

    public function test_a_new_record_without_a_status_is_active_where_its_list_has_that(): void
    {
        $this->actAs('super-admin');
        $store = self::API.'/entity/store/talk_changes';
        $hallId = $this->talk('Panel')->hall_id;

        $this->seedTalkChanges('entity_status');
        $uid = $this->postJson($store, ['hall_id' => $hallId])->assertCreated()->assertJsonPath('response_schema.data.status', 'active')->json('response_schema.data.uid');
        $this->assertDatabaseHas('talk_changes', ['uid' => $uid, 'status' => MasterList::id('entity_status', 'active')]);
        $this->postJson($store, ['hall_id' => $hallId, 'status' => 'inactive'])->assertCreated()->assertJsonPath('response_schema.data.status', 'inactive');
        $this->postJson($store, ['hall_id' => $hallId, 'status' => ''])->assertStatus(422)->assertJsonStructure(['response_schema' => ['errors' => ['status']]]);
    }

    public function test_a_new_record_must_have_a_status_where_its_list_has_no_active(): void
    {
        $this->actAs('super-admin');
        $this->seedTalkChanges('talk_status');
        $this->postJson(self::API.'/entity/store/talk_changes', ['hall_id' => $this->talk('Panel')->hall_id])
            ->assertStatus(422)->assertJsonPath('response_schema.errors', ['status' => ['The status field is required.']]);
    }

    /** As a module's seeder: the fields come from the table, where the status may not be empty. */
    private function seedTalkChanges(string $list): void
    {
        DB::table('entities')->where('table_name', 'talk_changes')->delete();
        (new class($list) extends BaseSeeder
        {
            protected string $moduleName = 'demo';

            protected string $description = 'Demo';

            public function __construct(string $list)
            {
                $this->entities = ['talk_changes' => ['table_name' => 'talk_changes', 'fields' => [], 'meta_fields' => [], 'lists' => ['status' => $list], 'api_writes' => true]];
            }

            protected function seedCustom(): void {}
        })->run();
        $this->assertTrue(json_decode(DB::table('entities')->where('table_name', 'talk_changes')->value('fields'), true)['status']['required']);
    }

    public function test_the_log_has_the_old_and_new_values_and_nothing_about_a_person(): void
    {
        DB::table('entities')->where('table_name', 'talks')->update(['api_writes' => true]);
        $this->actAs('super-admin');
        $panel = self::API."/entity/update/talks/{$this->talks['Panel']}";

        $this->putJson($panel, ['title' => 'Alumni panel', 'speaker' => 'Rahul Sen', 'status' => 'live',
            'meta' => ['planned_starts_at' => '2027-01-03 06:00:00', 'contact' => 'Rahul at the desk']])->assertOk();
        $changes = $this->log()[0][2];
        ksort($changes);
        $this->assertSame([
            'Contact' => [null, ActivityLog::PERSONAL],
            'Planned starts at' => [null, '2027-01-03 06:00:00'],
            'Speaker' => [ActivityLog::PERSONAL, ActivityLog::PERSONAL],
            'Status' => ['planned', 'live'],
            'Title' => ['Panel', 'Alumni panel'],
        ], $changes);
        $this->assertStringNotContainsString('Rahul', json_encode(DB::table('activity_metas')->get()));

        $this->putJson($panel, ['title' => 'Alumni panel'])->assertOk(); // nothing changed: no entry
        $this->deleteJson(str_replace('update', 'delete', $panel))->assertOk();
        $this->assertSame(['foundation.record_changed', 'foundation.record_deleted'], array_column($this->log(), 0));
        $this->assertSame([], $this->log()[1][2]);
    }

    public function test_a_business_entity_writes_one_entry_for_each_record_and_names_what_was_picked(): void
    {
        $this->registerDemoEntities();
        $tags = $this->registerEntity('Tag', 'tags', ['name' => ['name' => 'name', 'type' => 'string']]);
        $definition = $this->demoDefinition();
        $definition['version'] = 2;
        $definition['parts'][] = ['alias' => 'tags', 'entity_uid' => $tags, 'link' => ['type' => 'belongs_to_many', 'to' => 'customer',
            'pivot' => ['table' => 'customer_tag', 'foreign_pivot_key' => 'customer_id', 'related_pivot_key' => 'tag_id']]];
        app(BusinessEntityService::class)->create(['name' => 'Customer'], $definition);
        foreach (['gold' => 'Gold', 'retail' => 'Retail'] as $uid => $name) {
            DB::table('tags')->insert(['uid' => $uid, 'name' => $name, 'status' => 'active']);
        }
        $this->actAs('super-admin');
        Activity::query()->delete();

        $uid = $this->postJson(self::API.'/business-entity/store/customer', ['customer__name' => 'Asha', 'address__city' => 'Kolkata', 'tags' => ['gold']])
            ->assertCreated()->json('response_schema.data.uid');
        $this->assertSame([['foundation.record_created', 'customers', []], ['foundation.record_created', 'addresses', []]], $this->log());
        Activity::query()->delete();

        $this->putJson(self::API."/business-entity/update/customer/{$uid}", ['customer__name' => 'Asha', 'address__city' => 'Howrah', 'tags' => ['gold', 'retail'],
            'meta' => ['customer__phone' => '9800000000']])->assertOk();
        $this->assertSame([
            ['foundation.record_changed', 'customers', ['Phone' => [null, '******0000'], 'Tags' => ['Gold', 'Gold, Retail']]],
            ['foundation.record_changed', 'addresses', ['City' => ['Kolkata', 'Howrah']]],
        ], $this->log());
        $this->assertCount(1, Activity::query()->distinct()->pluck('request_id'));
    }

    public function test_the_event_of_a_saved_record_goes_out_after_the_outermost_commit(): void
    {
        $told = [];
        Event::listen(BusinessEntityRecordSaved::class, function ($event) use (&$told) {
            $told[] = $event->action;
        });

        DB::transaction(function () use (&$told) {
            app(BusinessEntityRecords::class)->save('hall-talks', $this->hall, ['talks' => [['uid' => $this->talks['Panel'], 'status' => 'live']]]);
            $this->assertSame([], $told);
        });
        $this->assertSame(['updated'], $told);
    }

    public function test_a_definition_says_which_rows_only_for_a_list_and_a_status_only_with_its_list(): void
    {
        $this->registerDemoEntities();
        $problem = function (array $parts): string {
            try {
                app(BusinessEntityDefinitionValidator::class)->validate(['version' => 2, 'parts' => $parts]);
            } catch (\InvalidArgumentException $e) {
                return $e->getMessage();
            }

            return '';
        };
        $link = ['type' => 'has_one', 'to' => 'customer', 'foreign_key' => 'customer_id'];

        $this->assertStringContainsString('"status" is a system column', $problem([['alias' => 'customer', 'entity' => 'customers', 'fields' => ['name', 'status']]]));
        $this->assertStringContainsString('"rows" can only be "sent"', $problem([
            ['alias' => 'customer', 'entity' => 'customers', 'fields' => ['name']],
            ['alias' => 'address', 'entity' => 'addresses', 'fields' => ['city'], 'link' => $link + ['rows' => 'sent']],
        ]));
        $this->assertSame('', $problem([
            ['alias' => 'customer', 'entity' => 'customers', 'fields' => ['name']],
            ['alias' => 'address', 'entity' => 'addresses', 'fields' => ['city'], 'link' => ['type' => 'has_many', 'rows' => 'sent'] + $link],
        ]));
    }
}
