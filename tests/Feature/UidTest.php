<?php

namespace Iquesters\Foundation\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Database\UidUpgrade;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\Tests\Fixtures\Uids\Kept\KeptController;
use Iquesters\Foundation\Tests\Fixtures\Uids\MovedController;
use Iquesters\Foundation\Tests\TestCase;

/** UUIDv7 uids, the move from ULIDs (the fixed rule, the upgrade migration) and old links. */
class UidTest extends TestCase
{
    private const OLD = '01M987GVCTSJ0C3HXQ4JJ1P48R';

    private const NEW = '01a25078-6d9a-7c80-81c7-b724a41b1118';

    protected function setUp(): void
    {
        parent::setUp();

        // A table as a module made it before: a 26-character uid.
        Schema::dropIfExists('uid_demo');
        Schema::create('uid_demo', function (Blueprint $table) {
            $table->id();
            $table->ulid('uid')->unique();
            $table->string('ref', 26)->nullable();
            $table->text('data')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('uid_demo');
        Schema::dropIfExists('uid_not_moved');
        parent::tearDown();
    }

    protected function defineRoutes($router): void
    {
        Uid::acceptLegacyFor(MovedController::class);

        Route::middleware('web')->group(function () {
            Route::get('/_uid/things/{uid}', [MovedController::class, 'show'])->where('uid', Uid::PATTERN);
            Route::post('/_uid/things/{uid}', [MovedController::class, 'show'])->where('uid', Uid::PATTERN);
            Route::get('/_uid/import/{token}', [MovedController::class, 'token'])->where('token', Uid::PATTERN);
            Route::get('/_uid/kept/{uid}', [KeptController::class, 'show']);
        });
        Route::middleware('api')->get('/api/_uid/things/{uid}', [MovedController::class, 'show'])->where('uid', Uid::PATTERN);
    }

    public function test_an_old_ulid_becomes_the_same_uuidv7_every_time(): void
    {
        $this->assertSame(self::NEW, Uid::fromLegacy(self::OLD));
        $this->assertSame(self::NEW, Uid::fromLegacy(strtolower(self::OLD)));
        $this->assertTrue(Uid::isUuid(self::NEW));
        $this->assertSame('7', self::NEW[14]);                       // version 7
        $this->assertContains(self::NEW[19], ['8', '9', 'a', 'b']); // RFC 9562 variant

        // The time comes first, so the order by time is kept.
        $earlier = Uid::fromLegacy('01M987GVCTSJ0C3HXQ4JJ1P48R');
        $later = Uid::fromLegacy('01M987GWGA1YDEETG2951PER5M');
        $this->assertLessThan(0, strcmp($earlier, $later));

        $this->assertSame(self::NEW, Uid::normalize(self::OLD));
        $this->assertSame(self::NEW, Uid::normalize(strtoupper(self::NEW)));
        $this->assertSame('riverside-alumni-meet', Uid::normalize('riverside-alumni-meet'));
    }

    public function test_new_uids_are_uuidv7(): void
    {
        $uid = Uid::make();

        $this->assertTrue(Uid::isUuid($uid));
        $this->assertSame(strtolower($uid), $uid);
        $this->assertSame('7', $uid[14]);
        $this->assertFalse(Uid::isLegacy($uid));
        $this->assertTrue(Uid::isLegacy(self::OLD));
        $this->assertFalse(Uid::isLegacy('riverside-alumni-meet-2027'));
        // Routes take both.
        $this->assertMatchesRegularExpression('#^(?:'.Uid::PATTERN.')$#', $uid);
        $this->assertMatchesRegularExpression('#^(?:'.Uid::PATTERN.')$#', self::OLD);
    }

    public function test_a_page_opened_by_an_old_link_goes_to_its_new_address(): void
    {
        $other = '01M987GWGA1YDEETG2951PER5M';

        $this->get('/_uid/things/'.self::OLD.'?organisation='.$other.'&q='.self::OLD)
            ->assertStatus(301)
            ->assertRedirect('/_uid/things/'.self::NEW.'?organisation='.Uid::fromLegacy($other).'&q='.self::OLD);

        // The new address is served as it is.
        $this->get('/_uid/things/'.self::NEW)->assertOk()->assertJsonPath('uid', self::NEW);
    }

    public function test_api_calls_and_sent_forms_are_converted_in_place(): void
    {
        $this->getJson('/api/_uid/things/'.self::OLD.'?organisation='.self::OLD)
            ->assertOk()
            ->assertJsonPath('uid', self::NEW)
            ->assertJsonPath('query.organisation', self::NEW);

        // Sent fields: only those named …uid / …uids; free text is never changed.
        $this->post('/_uid/things/'.self::OLD, [
            'organisation_uid' => self::OLD,
            'user_uids' => [self::OLD],
            'note' => self::OLD,
        ])
            ->assertOk()
            ->assertJsonPath('uid', self::NEW)
            ->assertJsonPath('input.organisation_uid', self::NEW)
            ->assertJsonPath('input.user_uids.0', self::NEW)
            ->assertJsonPath('input.note', self::OLD);

        // User-interface's schema ids: that module moves them over on its own (still ULIDs until then).
        $this->post('/_uid/things/'.self::OLD, ['table_schema_uid' => self::OLD, 'form_schema_uid' => self::OLD])
            ->assertOk()
            ->assertJsonPath('input.table_schema_uid', self::OLD)
            ->assertJsonPath('input.form_schema_uid', self::OLD);
    }

    public function test_old_links_are_converted_only_while_the_upgrade_migration_has_run(): void
    {
        $migration = '2026_12_09_000009_things_uids_to_uuid7';
        Uid::acceptLegacyFor(MovedController::class, $migration);

        // The code is out, `migrate` not run yet: the old ULID is still the record's uid.
        $this->get('/_uid/things/'.self::OLD)->assertOk()->assertJsonPath('uid', self::OLD);

        DB::table('migrations')->insert(['migration' => $migration, 'batch' => 99]);
        $this->get('/_uid/things/'.self::OLD)->assertStatus(301)->assertRedirect('/_uid/things/'.self::NEW);

        // Rolled back: its down() put the ULIDs back, so a converted address would find nothing.
        DB::table('migrations')->where('migration', $migration)->delete();
        $this->get('/_uid/things/'.self::OLD)->assertOk()->assertJsonPath('uid', self::OLD);
        $this->getJson('/api/_uid/things/'.self::OLD)->assertOk()->assertJsonPath('uid', self::OLD);
    }

    public function test_modules_that_keep_ulids_and_tokens_are_left_alone(): void
    {
        $this->get('/_uid/kept/'.self::OLD)->assertOk()->assertJsonPath('uid', self::OLD);
        $this->get('/_uid/import/'.self::OLD)->assertOk()->assertJsonPath('token', self::OLD);
    }

    public function test_the_upgrade_converts_rows_keeps_the_old_uid_and_can_run_again(): void
    {
        $other = '01M987GWGA1YDEETG2951PER5M';
        DB::table('uid_demo')->insert([
            ['uid' => self::OLD, 'ref' => $other, 'data' => '{"registration":"'.$other.'","path":"proofs/'.$other.'/a.png"}'],
            ['uid' => $other, 'ref' => null, 'data' => null],
        ]);

        UidUpgrade::tables(['uid_demo']);
        UidUpgrade::references('uid_demo', 'ref');
        UidUpgrade::jsonKeys('uid_demo', 'data', ['registration']);

        $type = collect(Schema::getColumns('uid_demo'))->firstWhere('name', 'uid')['type'];
        $this->assertStringContainsString('36', $type);
        $row = DB::table('uid_demo')->where('legacy_uid', self::OLD)->first();
        $this->assertSame(self::NEW, $row->uid);
        $this->assertSame(Uid::fromLegacy($other), $row->ref);
        // A uid saved under the key is converted; the same characters in a file path are not.
        $this->assertSame('{"registration":"'.Uid::fromLegacy($other).'","path":"proofs/'.$other.'/a.png"}', $row->data);

        // A row made since has room for its UUID; running it all again changes nothing.
        $fresh = Uid::make();
        DB::table('uid_demo')->insert(['uid' => $fresh]);
        $before = DB::table('uid_demo')->orderBy('id')->get()->toArray();
        UidUpgrade::tables(['uid_demo']);
        UidUpgrade::references('uid_demo', 'ref');
        UidUpgrade::jsonKeys('uid_demo', 'data', ['registration']);
        $this->assertEquals($before, DB::table('uid_demo')->orderBy('id')->get()->toArray());

        // down(): the references and the JSON back first (while legacy_uid is there), then the
        // old ULIDs; the row made since keeps its UUID, and the file path is untouched.
        DB::table('uid_demo')->where('uid', $fresh)->update(['ref' => $fresh, 'data' => '{"registration":"'.$fresh.'"}']);
        UidUpgrade::restoreReferences('uid_demo', 'ref', ['uid_demo']);
        UidUpgrade::restoreJsonKeys('uid_demo', 'data', ['registration'], ['uid_demo']);
        UidUpgrade::restore(['uid_demo']);
        $this->assertSame([self::OLD, $other, $fresh], DB::table('uid_demo')->orderBy('id')->pluck('uid')->all());
        $old = DB::table('uid_demo')->where('uid', self::OLD)->first();
        $this->assertSame($other, $old->ref);
        $this->assertSame('{"registration":"'.$other.'","path":"proofs/'.$other.'/a.png"}', $old->data);
        $made = DB::table('uid_demo')->where('uid', $fresh)->first();
        $this->assertSame([$fresh, '{"registration":"'.$fresh.'"}'], [$made->ref, $made->data]);
    }

    public function test_a_reference_comes_back_even_when_its_table_was_rolled_back_first(): void
    {
        $other = '01M987GWGA1YDEETG2951PER5M';
        DB::table('uid_demo')->insert([['uid' => self::OLD, 'ref' => $other], ['uid' => $other, 'ref' => null]]);
        UidUpgrade::tables(['uid_demo']);
        UidUpgrade::references('uid_demo', 'ref');

        // The table it points to was rolled back first (another module's down() ran before):
        // its uids are ULIDs again, legacy_uid still there.
        UidUpgrade::restore(['uid_demo']);
        UidUpgrade::restoreReferences('uid_demo', 'ref', ['uid_demo']);

        $this->assertSame($other, DB::table('uid_demo')->where('uid', self::OLD)->value('ref'));
    }

    public function test_a_table_not_moved_yet_still_gets_ulids(): void
    {
        Schema::create('uid_not_moved', function (Blueprint $table) {
            $table->id();
            $table->ulid('uid');
        });

        $this->assertTrue(Uid::isLegacy(Uid::makeFor('uid_not_moved')));
        $this->assertTrue(Uid::isUuid(Uid::makeFor('a_table_that_does_not_exist')));
    }
}
