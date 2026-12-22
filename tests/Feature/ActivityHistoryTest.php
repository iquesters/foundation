<?php

namespace Iquesters\Foundation\Tests\Feature;

use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Activity\ActivityReport;
use Iquesters\Foundation\Http\Controllers\ActivityController;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Foundation\Reporting\ReportScope;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Tests\TestCase;

/** The History tab of a record (activities/of/{table}/{uid}). */
class ActivityHistoryTest extends TestCase
{
    protected function tearDown(): void
    {
        ReportScope::resolveUsing(null);
        parent::tearDown();
    }

    public function test_a_super_admin_sees_what_was_done_to_the_record_newest_first_a_page_at_a_time(): void
    {
        $super = $this->makeUser('super-admin');
        $this->actingAs($super);
        $last = ActivityController::PER_PAGE + 5;
        foreach (range(1, $last) as $i) {
            ActivityLog::record('demo.order_noted', ['orders', 'order-1'], ['note' => "Step {$i}."], 7);
        }
        ActivityLog::record('demo.order_noted', ['orders', 'order-2'], ['note' => 'Another order'], 7);
        ActivityLog::record('demo.order_noted', ['payments', 'order-1'], ['note' => 'Another table'], 7);

        $first = $this->get('/activities/of/orders/order-1')->assertOk()
            ->assertSeeInOrder(["Step {$last}.", 'Step 6.'])->assertSee('IP address')->assertSee('Show older')
            ->assertDontSee('Step 5.')->assertDontSee('Another');
        preg_match('/data-history-older="([^"]+)"/', $first->getContent(), $older);
        $this->get(html_entity_decode($older[1]))->assertOk()
            ->assertSeeInOrder(['Step 5.', 'Step 1.'])->assertDontSee('Step 6.')->assertDontSee('Show older');
        $this->get('/activities/of/orders/order-9')->assertOk()->assertSee('Nothing has been recorded for this yet.');
    }

    public function test_an_organisations_admin_sees_only_their_organisations_entries_without_where_from(): void
    {
        $this->actingAs($this->makeUser('super-admin'));
        ActivityLog::record('demo.order_noted', ['orders', 'order-1'], ['note' => 'Ours'], 7);
        ActivityLog::record('demo.order_noted', ['orders', 'order-1'], ['note' => 'Theirs'], 8);

        $admin = $this->makeUser();
        ReportScope::resolveUsing(fn ($user) => $user->is($admin) ? [7] : []);
        $this->actingAs($admin)->get('/activities/of/orders/order-1')->assertOk()
            ->assertSee('Ours')->assertDontSee('Theirs')->assertDontSee('IP address')->assertDontSee('Device');

        // Anyone else: refused.
        $this->actingAs($this->makeUser())->get('/activities/of/orders/order-1')->assertForbidden();
    }

    public function test_an_entry_says_who_made_it_in_both_author_columns(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user);
        $own = ActivityLog::record('demo.order_noted', ['orders', 'order-1'], ['note' => 'Mine']);
        $system = ActivityLog::record('demo.order_noted', ['orders', 'order-1'], ['note' => 'By itself'], userId: Author::SYSTEM);

        foreach ([[$own, (int) $user->id], [$system, Author::SYSTEM]] as [$entry, $by]) {
            $this->assertDatabaseHas('activities', ['id' => $entry->id, 'created_by' => $by, 'updated_by' => $by]);
            $this->assertDatabaseHas('activity_metas', ['ref_parent' => $entry->id, 'meta_key' => 'note', 'created_by' => $by, 'updated_by' => $by]);
        }
        $this->assertSame(2, Activity::query()->where('record_uid', 'order-1')->count());
    }

    public function test_someone_who_is_no_longer_in_the_database_is_anonymous_not_the_system(): void
    {
        $super = $this->makeUser('super-admin');
        $gone = ActivityLog::record('demo.order_noted', ['orders', 'order-2'], userId: Author::SYSTEM);
        $who = fn () => app(ActivityReport::class)->query(ReportScope::for($super))->where('activities.id', $gone->id)
            ->selectRaw(app(ActivityReport::class)->columns(ReportScope::for($super))['who']['sql'].' AS who')->value('who');
        $this->assertSame('System', $who());

        Activity::query()->whereKey($gone->id)->update(['user_id' => 999999]);
        $this->assertSame('Anonymous', $who());
        $this->actingAs($super)->get('/activities/of/orders/order-2')->assertOk()->assertSee('Anonymous')->assertDontSee('System ·', false);
    }
}
