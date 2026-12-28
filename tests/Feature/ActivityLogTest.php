<?php

namespace Iquesters\Foundation\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Activity\ActivityReport;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Foundation\Models\Entity;
use Iquesters\Foundation\Models\MasterData;
use Iquesters\Foundation\Reporting\ReportScope;
use Iquesters\Foundation\Support\AccountLifecycle;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\EntityPermission;
use Iquesters\Foundation\Support\PersonalData;
use Iquesters\Foundation\Tests\TestCase;

/** Who did what, when (Activity\ActivityLog), and one person's data (Support\PersonalData). */
class ActivityLogTest extends TestCase
{
    public function test_an_action_is_kept_with_who_what_and_from_where_in_columns_and_metas(): void
    {
        ActivityLog::actions('demo', ['checked_in' => 'Checked in a registration']);
        $user = $this->makeUser('super-admin');
        $this->actingAs($user);

        $activity = ActivityLog::record('demo.checked_in', $user, ['gate' => 'Main gate', 'guests' => 3, 'vip' => true, 'email' => 'rahul@example.com', 'nothing' => null], 7);

        $this->assertDatabaseHas('activities', [
            'id' => $activity->id, 'action' => 'demo.checked_in', 'user_id' => $user->id, 'role' => 'super-admin',
            'record_type' => 'users', 'organisation_id' => 7, 'source' => 'host',
        ]);
        $metas = $activity->metaValues();
        $this->assertSame(['Main gate', '3', 'Yes', 'r***@gmail.com'], [$metas['gate'], $metas['guests'], $metas['vip'], $metas['email']]);
        $this->assertArrayHasKey('ip', $metas);
        $this->assertArrayNotHasKey('nothing', $metas);
        $this->assertSame('Checked in a registration', ActivityLog::describe($activity->fresh('metas'))['text']);
    }

    public function test_a_model_records_its_own_changes_field_by_field(): void
    {
        $this->actingAs($this->makeUser());
        $choice = MasterData::create(['key' => 'veg', 'value' => 'Veg', 'status' => 'active']);
        $choice->update(['value' => 'Vegetarian']);
        $choice->update(['value' => 'Vegetarian']); // nothing changed
        $choice->touch();                           // no field of the log
        $choice->delete();

        $this->assertSame(
            ['foundation.master_data_created', 'foundation.master_data_changed', 'foundation.master_data_deleted'],
            Activity::query()->orderBy('id')->pluck('action')->all()
        );
        $change = ActivityLog::describe(Activity::query()->with('metas')->where('action', 'foundation.master_data_changed')->first());
        $this->assertSame([['field' => 'Value', 'old' => 'Veg', 'new' => 'Vegetarian']], $change['changes']);
    }

    public function test_a_personal_value_is_never_kept_only_that_it_changed(): void
    {
        $this->defineUsers();
        $user = $this->makeUser();
        ActivityLog::recordChange('demo.profile', $user, ['name' => ['Old Name', 'New Name'], 'status' => ['active', 'inactive']]);

        $metas = Activity::query()->latest('id')->first()->metaValues();
        $this->assertSame([ActivityLog::PERSONAL, ActivityLog::PERSONAL, 'active', 'inactive'],
            [$metas['old.name'], $metas['new.name'], $metas['old.status'], $metas['new.status']]);
        $this->assertStringNotContainsString('New Name', json_encode($metas));
    }

    public function test_nothing_is_recorded_while_paused_and_a_failure_never_stops_the_action(): void
    {
        ActivityLog::without(fn () => ActivityLog::record('demo.import'));
        $this->assertSame(0, Activity::query()->count());

        $this->assertNull(ActivityLog::record('demo.broken', ['a table name far too long for its column '.str_repeat('x', 80), 'x']));
        $this->assertNotNull(ActivityLog::record('demo.next'));
    }

    public function test_a_refused_page_is_one_entry_and_the_log_is_for_admins(): void
    {
        $activity = ActivityLog::record('demo.something');
        $this->actingAs($this->makeUser());
        $this->get(route('activities.show', $activity->uid))->assertForbidden();
        $this->get(route('activities.show', $activity->uid))->assertForbidden();
        $this->assertSame(1, Activity::query()->where('action', 'foundation.access_refused')->count());

        $this->actingAs($this->makeUser('super-admin'));
        $this->get(route('activities.show', $activity->uid))->assertOk()->assertSee('Demo something');
    }

    public function test_an_organisations_admin_sees_only_their_organisations_entries(): void
    {
        $admin = $this->makeUser();
        ReportScope::resolveUsing(fn ($user) => $user->is($admin) ? [7] : []);
        try {
            $this->actingAs($this->makeUser());
            [$own, $other, $none] = [ActivityLog::record('demo.own', null, ['gate' => 'Main gate'], 7), ActivityLog::record('demo.other', null, [], 8), ActivityLog::record('demo.none')];
            $report = new ActivityReport;
            $this->assertTrue($report->visibleTo($admin));
            $this->assertFalse($report->visibleTo($this->makeUser()));
            $this->assertSame([$own->id], $report->query(ReportScope::for($admin))->pluck('activities.id')->all());
            $super = $this->makeUser('super-admin');
            // A super-admin: everything; one organisation chosen: its entries and those of none.
            $seen = $report->query(ReportScope::for($super))->pluck('activities.id')->all();
            $this->assertSame([], array_diff([$own->id, $other->id, $none->id], $seen));
            $chosen = $report->query(new ReportScope([7], $super))->pluck('activities.id')->all();
            $this->assertSame([], array_diff([$own->id, $none->id], $chosen));
            $this->assertNotContains($other->id, $chosen);

            $this->actingAs($admin);
            $this->get(route('activities.show', $own->uid))->assertOk()->assertSee('Main gate')->assertDontSee('IP address')->assertDontSee('Device');
            $this->get(route('activities.show', $other->uid))->assertForbidden();
            $this->get(route('activities.show', $none->uid))->assertForbidden();
            $this->actingAs($super)->get(route('activities.show', $own->uid))->assertOk()->assertSee('IP address');
        } finally {
            ReportScope::resolveUsing(null);
        }
    }

    public function test_old_entries_and_devices_are_deleted_only_after_the_days_set(): void
    {
        $this->actingAs($this->makeUser());
        $old = ActivityLog::record('demo.old');
        $new = ActivityLog::record('demo.new');
        DB::table('activities')->where('id', $old->id)->update(['created_at' => now()->subDays(400)]);
        DB::table('activity_metas')->where('ref_parent', $old->id)->update(['created_at' => now()->subDays(400)]);

        $this->artisan('activity:prune')->assertSuccessful();
        $this->assertSame(2, Activity::query()->count());

        $this->conf(['activity_device_days' => 180]);
        $this->artisan('activity:prune')->assertSuccessful();
        $this->assertSame([], $old->fresh()->metaValues());
        $this->assertArrayHasKey('ip', $new->fresh()->metaValues());

        $this->conf(['activity_days' => 365]);
        $this->artisan('activity:prune')->assertSuccessful();
        $this->assertSame([$new->id], Activity::query()->pluck('id')->all());
    }

    public function test_deleting_an_account_keeps_the_entries_without_where_from(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser();
        $this->actingAs($user);
        $activity = ActivityLog::record('demo.something', null, ['note' => 'kept']);

        AccountLifecycle::move($user->id, $other->id);
        $this->assertSame($other->id, (int) $activity->fresh()->user_id);
        AccountLifecycle::erase($other->id);
        $this->assertSame(['note' => 'kept'], $activity->fresh()->metaValues());
    }

    public function test_a_module_table_is_read_only_for_the_generic_api(): void
    {
        $admin = $this->makeUser('super-admin');
        Entity::create(['uid' => 'x1', 'entity_name' => 'activities', 'table_name' => 'activities', 'api_writes' => false, 'status' => 'active']);

        $this->assertTrue(EntityPermission::allows($admin, 'activities', 'view'));
        $this->assertFalse(EntityPermission::allows($admin, 'activities', 'update'));
        $this->assertFalse(EntityPermission::allowsThroughModel($admin, 'activities', 'delete'));
        $this->assertTrue(EntityPermission::allows($admin, 'demo_items', 'update'));
    }

    public function test_one_persons_data_is_read_from_the_definitions_without_secrets(): void
    {
        $this->defineUsers();
        Entity::create(['uid' => 'x2', 'entity_name' => 'activities', 'table_name' => 'activities', 'person_column' => 'user_id', 'status' => 'active']);
        $user = $this->makeUser();
        $other = $this->makeUser();
        $this->actingAs($user);
        ActivityLog::record('demo.something', null, ['note' => 'mine']);
        ActivityLog::record('demo.other', null, [], null, $other->id);

        $data = app(PersonalData::class)->of($user->id);
        $this->assertSame(['Activities', 'Users'], array_keys($data));
        $this->assertSame([$user->name], array_column($data['Users'], 'Name'));
        $this->assertStringNotContainsStringIgnoringCase('password', json_encode($data));
        $this->assertCount(1, $data['Activities']);
        $this->assertSame('mine', $data['Activities'][0]['Note']);

        $this->artisan('person:export', ['person' => $user->email])->assertSuccessful();
        $this->artisan('person:export', ['person' => 'nobody@example.test'])->assertFailed();
        $this->assertDatabaseHas('activities', ['action' => 'foundation.person_exported']);
        Storage::disk('local')->deleteDirectory('person-exports');
    }

    private function defineUsers(): void
    {
        Entity::create(['uid' => 'u1', 'entity_name' => 'users', 'table_name' => 'users', 'person_column' => 'id', 'status' => 'active', 'fields' => [
            'name' => ['name' => 'name', 'label' => 'Name', 'personal' => true],
            'email' => ['name' => 'email', 'label' => 'Email', 'personal' => true],
            'status' => ['name' => 'status', 'label' => 'Status'],
        ]]);
    }

    private function conf(array $values): void
    {
        ConfProvider::from(Module::FOUNDATION)->update($values);
        ConfProvider::forget();
    }
}
