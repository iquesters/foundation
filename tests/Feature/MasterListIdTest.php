<?php

namespace Iquesters\Foundation\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Database\Seeders\BaseSeeder;
use Iquesters\Foundation\Http\Controllers\BusinessEntityController;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Foundation\Models\BusinessEntity;
use Iquesters\Foundation\Models\Entity;
use Iquesters\Foundation\Models\MasterData;
use Iquesters\Foundation\Models\Module;
use Iquesters\Foundation\Services\BusinessEntitySchemaGenerator;
use Iquesters\Foundation\Services\FormSchemaGenerator;
use Iquesters\Foundation\Services\Schema\EntitySchemaService;
use Iquesters\Foundation\Support\EntityDefinitions;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Support\PersonalData;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\Tests\Fixtures\Talk;
use Iquesters\Foundation\Tests\Fixtures\TalkDemo;
use Iquesters\Foundation\Tests\TestCase;

/** A status kept as the id of its master data row: from key to id and back, everywhere it is used. */
class MasterListIdTest extends TestCase
{
    use TalkDemo;

    private function row(string $list, string $key): MasterData
    {
        $parent = MasterData::query()->where('key', $list)->where('parent_id', 0)->orderBy('id')->first();

        return MasterData::query()->where('parent_id', $parent->id)->where('key', $key)->orderBy('id')->first();
    }

    public function test_a_key_has_an_id_and_back_and_a_missing_list_is_written(): void
    {
        MasterList::define('size', 'Size', ['s' => 'Small', 'm' => 'Medium']);
        $this->assertDatabaseMissing('master_data', ['key' => 'size']);

        $id = MasterList::id('size', 'm');
        $this->assertSame((int) $this->row('size', 'm')->id, $id);
        $this->assertSame('m', MasterList::keyOf('size', $id));
        $this->assertSame('m', MasterList::keyOf('size', (string) $id));
        $this->assertNull(MasterList::keyOf('size', null));
        $this->assertNull(MasterList::keyOf('size', MasterList::id('entity_status', 'active')));
        $this->assertTrue(MasterList::has('size', 's'));
        $this->assertFalse(MasterList::has('size', 'xl'));

        $this->expectException(\LogicException::class);
        MasterList::id('size', 'xl');
    }

    public function test_a_saved_id_keeps_its_meaning_when_its_row_is_hidden_or_deleted(): void
    {
        MasterList::define('size', 'Size', ['s' => 'Small', 'm' => 'Medium']);
        [$small, $medium] = [MasterList::id('size', 's'), MasterList::id('size', 'm')];

        $this->row('size', 's')->update(['status' => 'inactive']);
        $this->row('size', 'm')->update(['status' => 'deleted']);

        $this->assertSame([], MasterList::keys('size', ['s', 'm']));
        $this->assertSame(['s', 'm'], [MasterList::keyOf('size', $small), MasterList::keyOf('size', $medium)]);
        $this->assertSame([$small, $medium], [MasterList::id('size', 's'), MasterList::id('size', 'm')]);
    }

    public function test_a_model_uses_the_word_and_the_table_has_the_id(): void
    {
        $this->talkDemo();
        ActivityLog::actions('demo', ['talk_changed' => 'Changed a talk']);
        $talk = $this->talk('Panel');
        $this->assertSame('planned', $talk->status);

        $talk->status = 'live';
        $this->assertTrue($talk->isDirty('status'));
        $talk->save();
        $this->assertSame(MasterList::id('talk_status', 'live'), (int) DB::table('talks')->where('id', $talk->id)->value('status'));
        $this->assertSame('live', $talk->fresh()->status);
        $this->assertSame(1, Talk::query()->where('status', MasterList::id('talk_status', 'live'))->count());

        $change = ActivityLog::describe(Activity::query()->with('metas')->where('action', 'demo.talk_changed')->sole());
        $this->assertSame([['field' => 'Status', 'old' => 'planned', 'new' => 'live']], $change['changes']);

        $talk->update(['status' => null]);
        $this->assertNull($talk->fresh()->status);

        $this->expectException(\LogicException::class);
        $talk->status = 'sleeping';
    }

    public function test_metas_work_with_a_number_as_with_the_word(): void
    {
        $this->talkDemo();
        $talk = $this->talk('Panel');
        $talk->setMeta('started_at', '2027-01-03 06:02:00');

        $this->assertDatabaseHas('talk_metas', ['ref_parent' => $talk->id, 'meta_key' => 'started_at', 'status' => MasterList::id('entity_status', 'active')]);
        $this->assertSame('2027-01-03 06:02:00', $talk->getMeta('started_at'));
        $this->assertSame(['started_at' => '2027-01-03 06:02:00'], $talk->metaValues());

        foreach (['inactive', 'deleted'] as $off) {
            $talk->metas()->update(['status' => MasterList::id('entity_status', $off)]);
            $this->assertNull($talk->getMeta('started_at'));
            $this->assertNull($talk->fresh('metas')->getMeta('started_at'));
            $this->assertSame([], $talk->metaValues());
        }

        // The older ones, with the word.
        $word = MasterData::create(['key' => 'food', 'value' => 'Food', 'status' => 'active']);
        $word->setMetas(['icon' => 'leaf', 'sort' => 1]);
        $word->metas()->where('meta_key', 'sort')->update(['status' => 'deleted']);
        $this->assertSame(['icon' => 'leaf'], $word->metaValues());
    }

    public function test_a_persons_own_data_shows_the_word_not_the_id(): void
    {
        $this->talkDemo();
        $user = $this->makeUser();
        DB::table('entities')->where('table_name', 'talks')->update(['person_column' => 'created_by']);
        DB::table('talks')->where('uid', $this->talks['Panel'])->update(['created_by' => $user->id]);
        EntityDefinitions::forget();

        $this->assertSame(['planned'], array_column(app(PersonalData::class)->of($user->id)['Talks'], 'Status'));
    }

    public function test_the_admin_screens_keep_and_offer_the_list_of_a_status(): void
    {
        $this->talkDemo();
        $this->actingAs($this->makeUser('super-admin'));
        $talks = Entity::where('table_name', 'talks')->sole();
        $module = Module::create(['uid' => Uid::makeFor('modules'), 'name' => 'talks', 'description' => 'Talks', 'status' => 'active']);

        // The builder: a part's status can be ticked where it names its list.
        $of = fn (string $table) => collect(app(BusinessEntityController::class)->create()->getData()['entities'])->firstWhere('table', $table)['fields'];
        $this->assertSame([false], collect($of('talks'))->where('name', 'status')->pluck('system')->all());

        // The entity screen: saved with another description, its lists are as before.
        // The form and table schemas are models of iquesters/user-interface.
        $this->mock(EntitySchemaService::class)->shouldReceive('syncFormSchema')->once()->withArgs(fn ($entity, array $fields) => $fields['kind']['master_data'] === 'talk_status');
        $status = $talks->fields['status'];
        $talks->update(['fields' => ['kind' => ['name' => 'kind', 'type' => 'bigint', 'label' => 'Kind', 'master_data' => 'talk_status']] + $talks->fields]);
        $this->put("/entity/entities/{$talks->uid}", ['entity_name' => 'talks', 'ref_module' => $module->id, 'desc' => 'All talks', 'fields' => json_encode([
            ['name' => 'kind', 'type' => 'integer', 'label' => 'Kind', 'input_type' => 'number'],
            ['name' => 'title', 'type' => 'string', 'label' => 'Title', 'input_type' => 'text'],
        ])])->assertRedirect();
        $this->assertNull(session('error'));
        $saved = $talks->fresh();
        $this->assertSame(['All talks', 'talk_status'], [$saved->desc, $saved->fields['kind']['master_data']]);
        $this->assertEquals($status, $saved->fields['status']);
        $this->assertArrayNotHasKey('master_data', $saved->fields['title']);

        // A generated form offers the list, not a number.
        [$field, $title] = app(FormSchemaGenerator::class)->formFields([$status + ['input_type' => 'number'], $saved->fields['title']], false);
        $this->assertSame(['select', ['master_data' => 'talk_status', 'exclude' => ['deleted']], 'text'], [$field['type'], $field['optionsFrom'], $title['type']]);
        // So does the form of a business entity, where the field is "run__status".
        $run = BusinessEntity::where('slug', 'hall-run')->sole();
        $fields = collect(app(BusinessEntitySchemaGenerator::class)->formSchema($run, $run->parsedDefinition())['fields'])->keyBy('id');
        $this->assertSame(['master_data' => 'entity_status', 'exclude' => ['deleted']], $fields['run__status']['optionsFrom']);
    }

    public function test_an_admin_changes_the_name_of_a_status_not_its_key_and_cannot_delete_it(): void
    {
        MasterList::seed('entity_status');
        $this->actingAs($this->makeUser('super-admin'));
        $row = $this->row('entity_status', 'active');
        $list = $row->parent;

        $this->put(route('master-data.update', $row->id), ['key' => 'active', 'value' => 'In use', 'parent_id' => $list->id])->assertSessionHas('success');
        $this->assertSame('In use', MasterList::label('entity_status', 'active'));

        $this->put(route('master-data.update', $row->id), ['key' => 'on', 'value' => 'On', 'parent_id' => $list->id])->assertSessionHas('error');
        $this->put(route('master-data.update', $row->id), ['key' => 'active', 'value' => 'On', 'parent_id' => 0])->assertSessionHas('error');
        $this->put(route('master-data.update', $list->id), ['key' => 'statuses', 'value' => 'On'])->assertSessionHas('error');
        $this->delete(route('master-data.destroy', $row->id))->assertSessionHas('error');
        $this->delete(route('master-data.destroy', $list->id))->assertSessionHas('error');
        $this->assertSame(['active', 'In use', 'active'], [$row->fresh()->key, $row->fresh()->value, $row->fresh()->status]);

        // Any other list as before.
        $other = MasterData::create(['key' => 'food', 'value' => 'Food', 'parent_id' => 0, 'status' => 'active']);
        $this->put(route('master-data.update', $other->id), ['key' => 'meal', 'value' => 'Meal'])->assertSessionHas('success');
        $this->delete(route('master-data.destroy', $other->id))->assertSessionHas('success');
        $this->assertSame('deleted', $other->fresh()->status);
    }

    public function test_a_locked_list_takes_no_new_key(): void
    {
        $this->actingAs($this->makeUser('super-admin'));
        MasterList::id('entity_status', 'active');
        $locked = $this->row('entity_status', 'active')->parent;
        $words = 'The app uses the keys of this list, so no key can be added to it.';
        $this->post(route('master-data.store'), ['key' => 'paused', 'value' => 'Paused', 'parent_id' => $locked->id])->assertSessionHas('error', $words);
        $this->assertDatabaseMissing('master_data', ['key' => 'paused']);

        // Any other list does, but its choices can't be moved to a locked one.
        MasterList::define('size', 'Size', ['s' => 'Small']);
        MasterList::id('size', 's');
        $size = $this->row('size', 's')->parent;
        $this->post(route('master-data.store'), ['key' => 'xl', 'value' => 'Extra large', 'parent_id' => $size->id])->assertSessionHas('success');
        $row = $this->row('size', 'xl');
        $this->put(route('master-data.update', $row->id), ['key' => 'xl', 'value' => 'Huge', 'parent_id' => $locked->id])->assertSessionHas('error', $words);
        $this->assertSame([(int) $size->id, 'Extra large'], [(int) $row->fresh()->parent_id, $row->fresh()->value]);
        $this->put(route('master-data.update', $row->id), ['key' => 'xl', 'value' => 'Huge', 'parent_id' => $size->id])->assertSessionHas('success');
    }

    public function test_a_seeder_says_which_list_a_column_holds(): void
    {
        (new class extends BaseSeeder
        {
            protected string $moduleName = 'demo';

            protected string $description = 'Demo';

            protected array $entities = [
                'talks' => ['table_name' => 'talks', 'fields' => [], 'meta_fields' => [], 'personal' => ['speaker'], 'lists' => ['status' => 'talk_status'], 'api_writes' => false],
                // With its fields written out.
                'halls' => ['table_name' => 'halls', 'fields' => [
                    'name' => ['name' => 'name', 'type' => 'string', 'label' => 'Name'],
                    'status' => ['name' => 'status', 'type' => 'bigint', 'label' => 'Status'],
                    'kind' => ['name' => 'kind', 'type' => 'bigint', 'label' => 'Kind', 'master_data' => 'hall_kind'],
                ], 'meta_fields' => [], 'lists' => ['status' => 'talk_status', 'kind' => 'talk_status', 'gone' => 'talk_status'], 'api_writes' => false],
            ];

            protected function seedCustom(): void {}
        })->run();

        $fields = json_decode(DB::table('entities')->where('table_name', 'talks')->value('fields'), true);
        $this->assertSame('talk_status', $fields['status']['master_data']);
        $this->assertArrayNotHasKey('master_data', $fields['title']);
        $this->assertTrue($fields['speaker']['personal']);

        $fields = json_decode(DB::table('entities')->where('table_name', 'halls')->value('fields'), true);
        $this->assertSame(['name', 'status', 'kind'], array_keys($fields));
        $this->assertSame(['talk_status', 'hall_kind'], [$fields['status']['master_data'], $fields['kind']['master_data']]);
        $this->assertArrayNotHasKey('master_data', $fields['name']);
    }
}
