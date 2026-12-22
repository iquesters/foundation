<?php

namespace Iquesters\Foundation\Tests\Feature;

use Iquesters\Foundation\Services\Entity\EntityPresenter;
use Iquesters\Foundation\Tests\TestCase;

/** Who a record says made it: a person, "System" for 0, "Not recorded" when it is empty, "Anonymous" when they are gone. */
class EntityPresenterTest extends TestCase
{
    public function test_zero_is_the_system_and_empty_is_not_recorded(): void
    {
        $user = $this->makeUser();
        $name = fn (array $record) => app(EntityPresenter::class)->one((object) ($record + ['updated_at' => now()]))->detail_summary['user_name'];

        $this->assertSame('System', $name(['created_by' => 0, 'updated_by' => 0]));
        $this->assertSame('Not recorded', $name(['created_by' => null, 'updated_by' => null]));
        $this->assertSame($user->name, $name(['created_by' => $user->id, 'updated_by' => null]));
        // Their account is no longer in the database.
        $this->assertSame('Anonymous', $name(['created_by' => 999999, 'updated_by' => null]));
        // A table without authors (e.g. users) names nobody.
        $this->assertNull($name(['name' => 'Asha']));
    }
}
