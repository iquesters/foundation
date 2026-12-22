<?php

namespace Iquesters\Foundation\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Database\SchemaHardening;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\Testing\StopsMigrations;
use Iquesters\Foundation\Tests\TestCase;

class SchemaHardeningTest extends TestCase
{
    use StopsMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('demo_metas', function (Blueprint $t) {
            $t->id();
            $t->bigInteger('ref_parent')->unsigned()->nullable();
            $t->string('meta_key');
            $t->string('meta_value');
            $t->bigInteger('created_by')->default(0);
            $t->bigInteger('updated_by')->default(0);
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('demo_metas');

        parent::tearDown();
    }

    public function test_hardens_meta_table_and_is_idempotent(): void
    {
        $user = $this->makeUser();

        DB::table('demo_metas')->insert([
            ['ref_parent' => 1, 'meta_key' => 'theme', 'meta_value' => 'old', 'created_by' => 0, 'updated_by' => 0],
            ['ref_parent' => 1, 'meta_key' => 'theme', 'meta_value' => 'new', 'created_by' => $user->id, 'updated_by' => 999999],
            ['ref_parent' => 2, 'meta_key' => 'theme', 'meta_value' => 'other', 'created_by' => 0, 'updated_by' => 0],
        ]);

        foreach (range(1, 2) as $run) {
            SchemaHardening::longText('demo_metas', 'meta_value');
            SchemaHardening::uniqueMetaKeys('demo_metas');
            SchemaHardening::authors('demo_metas');
        }

        // Duplicate removed, newest kept.
        $this->assertSame(2, DB::table('demo_metas')->count());
        $this->assertSame('new', DB::table('demo_metas')->where('ref_parent', 1)->value('meta_value'));

        // 0 stays, and so does every id, also of someone no longer there.
        $row = DB::table('demo_metas')->where('ref_parent', 1)->first();
        $this->assertSame($user->id, (int) $row->created_by);
        $this->assertSame(999999, (int) $row->updated_by);
        $this->assertEquals(0, DB::table('demo_metas')->where('ref_parent', 2)->value('created_by'));

        // Long values now fit.
        DB::table('demo_metas')->where('ref_parent', 2)->update(['meta_value' => str_repeat('x', 1000)]);
        $this->assertSame(1000, strlen(DB::table('demo_metas')->where('ref_parent', 2)->value('meta_value')));

        // Unique index enforced.
        $this->expectException(QueryException::class);
        DB::table('demo_metas')->insert(['ref_parent' => 2, 'meta_key' => 'theme', 'meta_value' => 'dup']);
    }

    public function test_foundations_own_changes_run_again_after_a_stop_halfway(): void
    {
        $dir = __DIR__.'/../../database/migrations/2026_12_22_00000';
        $id = DB::table('entities')->insertGetId(['uid' => Uid::make(), 'entity_name' => 'Demo', 'slug' => 'demo', 'status' => 'active', 'table_name' => 'demo_table']);
        $entities = require $dir.'1_entity_definition_columns.php';
        $this->stopAndRunAgain($entities, '/drop.*`person_column`/', 'down');
        $this->assertSame('demo_table', DB::table('entity_metas')->where('ref_parent', $id)->where('meta_key', 'table_name')->value('meta_value'));
        $this->stopAndRunAgain($entities, '/delete from `entity_metas`/');
        $this->assertSame('demo_table', DB::table('entities')->where('id', $id)->value('table_name'));

        $order = require $dir.'3_master_data_order.php';
        $this->stopAndRunAgain($order, '/drop `sort`/', 'down');
        $this->stopAndRunAgain($order, '/add index/');
        $this->assertTrue(Schema::hasIndex('master_data', ['parent_id', 'sort']));

        $log = require $dir.'2_create_activities_tables.php';
        $log->down();
        $this->stopAndRunAgain($log, '/create table `activity_metas`/');
        $this->assertTrue(Schema::hasTable('activity_metas'));
    }

    public function test_a_table_made_in_the_builder_earlier_takes_the_system_as_its_author(): void
    {
        foreach (['demo_built', 'demo_built_metas'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->foreignId('created_by')->nullable()->constrained('users');
                $t->foreignId('updated_by')->nullable()->constrained('users');
                $t->foreignId('deleted_by')->nullable()->constrained('users');
            });
        }
        try {
            $user = $this->makeUser();
            DB::table('demo_built')->insert([['created_by' => null, 'updated_by' => null], ['created_by' => $user->id, 'updated_by' => $user->id]]);
            $entity = DB::table('entities')->insertGetId(['uid' => Uid::make(), 'entity_name' => 'Demo built', 'slug' => 'demo-built', 'status' => 'active']);
            DB::table('entity_metas')->insert(['ref_parent' => $entity, 'meta_key' => 'published_table_name', 'meta_value' => 'demo_built', 'status' => 'active']);
            $migration = require __DIR__.'/../../database/migrations/2026_12_22_000010_builder_tables_authors_zero_is_system.php';

            foreach (range(1, 2) as $run) {
                $migration->up();
                $this->assertSame([], Schema::getForeignKeys('demo_built'));
                $this->assertSame([], Schema::getForeignKeys('demo_built_metas'));
                $this->assertSame([0, $user->id], DB::table('demo_built')->orderBy('id')->pluck('created_by')->map(fn ($id) => (int) $id)->all());
            }
            $this->assertSame(2, DB::table('demo_built')->whereNull('deleted_by')->count(), 'not deleted stays empty');
            DB::table('demo_built')->insert(['created_by' => 0, 'updated_by' => 0, 'deleted_by' => 0]);

            $migration->down();
            $this->assertSame([null, $user->id, null], DB::table('demo_built')->orderBy('id')->pluck('created_by')->map(fn ($id) => $id === null ? null : (int) $id)->all());
        } finally {
            Schema::dropIfExists('demo_built_metas');
            Schema::dropIfExists('demo_built');
        }
    }

    public function test_authors_lose_their_foreign_key_and_the_database_never_fills_in_zero(): void
    {
        $user = $this->makeUser();
        // As an older version left it: a nullable foreign key.
        Schema::table('demo_metas', function (Blueprint $t) {
            $t->unsignedBigInteger('created_by')->nullable()->default(null)->change();
        });
        Schema::table('demo_metas', fn (Blueprint $t) => $t->foreign('created_by')->references('id')->on('users')->nullOnDelete());
        DB::table('demo_metas')->insert([['ref_parent' => 1, 'meta_key' => 'k', 'meta_value' => 'v', 'created_by' => null], ['ref_parent' => 2, 'meta_key' => 'k', 'meta_value' => 'v', 'created_by' => $user->id]]);

        SchemaHardening::authors('demo_metas');

        $this->assertSame([], Schema::getForeignKeys('demo_metas'));
        // Empty meant the system until now.
        $this->assertEquals([0, $user->id], DB::table('demo_metas')->orderBy('ref_parent')->pluck('created_by')->all());
        $this->assertNotContains(null, DB::table('demo_metas')->pluck('created_by')->all());
        // From now on nobody named is empty, and can be found.
        DB::table('demo_metas')->insert(['ref_parent' => 3, 'meta_key' => 'k', 'meta_value' => 'v']);
        $this->assertNull(DB::table('demo_metas')->where('ref_parent', 3)->value('created_by'));

        SchemaHardening::authorsBack('demo_metas');
        $this->assertNull(DB::table('demo_metas')->where('ref_parent', 1)->value('created_by'));
    }

    public function test_someone_who_is_no_longer_there_does_not_become_the_system(): void
    {
        DB::table('demo_metas')->insert(['ref_parent' => 1, 'meta_key' => 'k', 'meta_value' => 'v', 'created_by' => 999999]);

        SchemaHardening::authors('demo_metas');
        $this->assertEquals(999999, DB::table('demo_metas')->value('created_by'));
        SchemaHardening::authorsBack('demo_metas');
        $this->assertEquals(999999, DB::table('demo_metas')->value('created_by'));
    }
}
