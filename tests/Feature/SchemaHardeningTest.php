<?php

namespace Iquesters\Foundation\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Database\SchemaHardening;
use Iquesters\Foundation\Tests\TestCase;

class SchemaHardeningTest extends TestCase
{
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

        // 0 stays, ids of nobody become 0; real ids are kept.
        $row = DB::table('demo_metas')->where('ref_parent', 1)->first();
        $this->assertSame($user->id, (int) $row->created_by);
        $this->assertSame(0, (int) $row->updated_by);
        $this->assertNotNull($row->updated_by);
        $this->assertEquals(0, DB::table('demo_metas')->where('ref_parent', 2)->value('created_by'));

        // Long values now fit.
        DB::table('demo_metas')->where('ref_parent', 2)->update(['meta_value' => str_repeat('x', 1000)]);
        $this->assertSame(1000, strlen(DB::table('demo_metas')->where('ref_parent', 2)->value('meta_value')));

        // Unique index enforced.
        $this->expectException(QueryException::class);
        DB::table('demo_metas')->insert(['ref_parent' => 2, 'meta_key' => 'theme', 'meta_value' => 'dup']);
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
}
