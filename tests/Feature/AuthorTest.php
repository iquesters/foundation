<?php

namespace Iquesters\Foundation\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Database\SchemaHardening;
use Iquesters\Foundation\Models\MasterData;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Tests\Fixtures\TiedNote;
use Iquesters\Foundation\Tests\TestCase;

/** created_by / updated_by: a user, 0 for the system, empty when the code forgot (Support\Author). */
class AuthorTest extends TestCase
{
    private function make(string $key, array $more = []): MasterData
    {
        return MasterData::query()->create(['key' => $key, 'value' => $key, 'parent_id' => 0, 'status' => 'active'] + $more)->fresh();
    }

    public function test_nobody_signed_in_is_the_system(): void
    {
        $this->assertSame(0, Author::current());
        $row = $this->make('a');
        $this->assertSame(['0', '0'], [(string) $row->created_by, (string) $row->updated_by]);

        $user = $this->makeUser();
        $theirs = $this->make('b', ['created_by' => $user->id]);
        $this->assertEquals([$user->id, 0], [$theirs->created_by, $theirs->updated_by]);
        // A later save without an author leaves who changed it last.
        $theirs->update(['updated_by' => $user->id]);
        $theirs->update(['value' => 'c']);
        $this->assertEquals($user->id, $theirs->fresh()->updated_by);
        $theirs->update(['updated_by' => null]);
        $this->assertSame('0', (string) $theirs->fresh()->updated_by);
    }

    public function test_a_table_still_tied_to_users_keeps_an_empty_author_until_its_module_is_updated(): void
    {
        $model = new TiedNote;
        Schema::create('tied_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->unsignedBigInteger('updated_by')->nullable();
        });
        $first = $model->newQuery()->create()->fresh();
        $this->assertNull($first->created_by);
        $this->assertSame('0', (string) $first->updated_by);
        $this->assertSame(['created_by' => null, 'updated_by' => 0], Author::systemFor('tied_notes'));

        SchemaHardening::authors('tied_notes');
        $this->assertSame('0', (string) $model->newQuery()->create()->fresh()->created_by);
        $this->assertSame(Author::system(), Author::systemFor('tied_notes'));
    }

    public function test_a_forgotten_author_stays_empty_and_the_system_says_so_itself(): void
    {
        $this->actingAs($user = $this->makeUser());
        $this->assertSame($user->id, Author::current());

        $this->assertNull($this->make('forgotten')->created_by);
        $this->assertSame('0', (string) $this->make('system', Author::system())->created_by);
    }
}
