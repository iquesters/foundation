<?php

namespace Iquesters\Foundation\Tests\Feature;

use Iquesters\Foundation\Models\MasterData;
use Iquesters\Foundation\Support\Author;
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

    public function test_a_forgotten_author_stays_empty_and_the_system_says_so_itself(): void
    {
        $this->actingAs($user = $this->makeUser());
        $this->assertSame($user->id, Author::current());

        $this->assertNull($this->make('forgotten')->created_by);
        $this->assertSame('0', (string) $this->make('system', Author::system())->created_by);
    }
}
