<?php

namespace Iquesters\Foundation\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Models\Module;
use Iquesters\Foundation\Services\Navigation\NavigationSync;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\Tests\TestCase;

/** Upgrading from a version that had modules and their menus, but no navigation_items table yet. */
class NavigationUpgradeTest extends TestCase
{
    protected function tearDown(): void
    {
        // The tables were dropped and made again here (that commits): a fresh database for the next test.
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    public function test_the_menus_are_copied_before_the_uids_are_widened_then_become_uuids(): void
    {
        $create = require dirname(__DIR__, 2).'/database/migrations/2026_11_20_000001_create_navigation_items_table.php';
        $uuids = require dirname(__DIR__, 2).'/database/migrations/2026_12_09_000001_foundation_uids_to_uuid7.php';
        // As it was before: no table. (What this process knew about it goes too.)
        $create->down();
        (new \ReflectionProperty(Uid::class, 'wide'))->setValue(null, []);
        $this->module('shop', [['label' => 'Orders', 'route' => 'shop.orders', 'children' => [['label' => 'Returns', 'route' => 'shop.returns']]]]);

        $create->up();

        $items = DB::table('navigation_items')->where('key', 'like', 'shop.%')->pluck('uid', 'key');
        $this->assertEqualsCanonicalizing(['shop.dashboard', 'shop.orders', 'shop.orders.returns', 'shop.orders.self'], $items->keys()->all());
        foreach ($items as $uid) {
            $this->assertTrue(Uid::isLegacy($uid), $uid);
        }

        // The next migration widens the column: those become UUIDs, and so are the ones made after it in the same run.
        $uuids->up();
        app(NavigationSync::class)->syncModule($this->module('blog', [['label' => 'Posts', 'route' => 'blog.posts']]));

        $this->assertSame(Uid::fromLegacy($items['shop.orders']), DB::table('navigation_items')->where('key', 'shop.orders')->value('uid'));
        foreach (DB::table('navigation_items')->pluck('uid') as $uid) {
            $this->assertTrue(Uid::isUuid($uid), $uid);
        }
        $this->assertNotNull(DB::table('navigation_items')->where('key', 'blog.posts')->value('uid'));
        $this->assertTrue(Schema::hasColumn('navigation_items', 'legacy_uid'));
    }

    private function module(string $name, array $menu): Module
    {
        $module = Module::create(['uid' => Uid::makeFor('modules'), 'name' => $name, 'description' => $name, 'status' => 'active']);
        DB::table('module_metas')->insert(['ref_parent' => $module->id, 'meta_key' => 'module_sidebar_menu', 'meta_value' => json_encode($menu), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        return $module;
    }
}
