<?php

namespace Iquesters\Foundation\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Support\AccountLifecycle;
use Iquesters\Foundation\Tests\TestCase;

/** What each module registers for deleting and merging accounts, and how it is run. */
class AccountLifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // A temporary table: MySQL commits the test's transaction on CREATE/DROP TABLE
        // otherwise, and the rollback this test checks would have nothing to roll back to.
        Schema::create('lifecycle_demo', function (Blueprint $table) {
            $table->temporary();
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('name')->nullable();
        });
    }

    protected function tearDown(): void
    {
        foreach (['demo-a', 'demo-b'] as $module) {
            AccountLifecycle::blocker($module, fn () => []);
            AccountLifecycle::eraser($module, fn () => null);
            AccountLifecycle::mover($module, fn () => []);
        }
        DB::statement('DROP TEMPORARY TABLE IF EXISTS lifecycle_demo');
        parent::tearDown();
    }

    public function test_blockers_from_every_module_are_collected_once_each(): void
    {
        AccountLifecycle::blocker('demo-a', fn (int $id) => $id === 7 ? ['A payment is being checked.', ' '] : []);
        AccountLifecycle::blocker('demo-b', fn (int $id) => ['A payment is being checked.', 'The only admin of Club.']);

        $this->assertSame(['A payment is being checked.', 'The only admin of Club.'], AccountLifecycle::blockersFor(7));
        // Registering again replaces (a module boots once per request, tests boot it again).
        AccountLifecycle::blocker('demo-b', fn () => []);
        $this->assertSame([], AccountLifecycle::blockersFor(8));
    }

    public function test_erasers_and_movers_run_in_one_transaction(): void
    {
        DB::table('lifecycle_demo')->insert([['user_id' => 1, 'name' => 'Asha'], ['user_id' => 2, 'name' => 'Ravi']]);
        AccountLifecycle::eraser('demo-a', fn (int $id) => DB::table('lifecycle_demo')->where('user_id', $id)->update(['name' => 'Deleted user']));
        AccountLifecycle::mover('demo-a', function (int $from, int $to) {
            DB::table('lifecycle_demo')->where('user_id', $from)->update(['user_id' => $to]);

            return ['Moved one row.'];
        });

        AccountLifecycle::erase(1);
        $this->assertSame('Deleted user', DB::table('lifecycle_demo')->where('user_id', 1)->value('name'));
        $this->assertSame(['Moved one row.'], AccountLifecycle::move(2, 1));
        $this->assertSame(2, DB::table('lifecycle_demo')->where('user_id', 1)->count());

        // One module failing undoes what the others did.
        DB::table('lifecycle_demo')->insert(['user_id' => 4, 'name' => 'Mira']);
        AccountLifecycle::eraser('demo-b', function (int $id) {
            DB::table('lifecycle_demo')->where('user_id', $id)->update(['name' => 'half']);
            throw new \RuntimeException('stop');
        });
        try {
            AccountLifecycle::erase(4);
        } catch (\RuntimeException) {
        }
        $this->assertSame('Mira', DB::table('lifecycle_demo')->where('user_id', 4)->value('name'));
        $this->assertContains('demo-a', AccountLifecycle::registered()['erasers']);
    }
}
