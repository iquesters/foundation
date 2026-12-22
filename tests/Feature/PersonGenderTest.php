<?php

namespace Iquesters\Foundation\Tests\Feature;

use Iquesters\Foundation\Support\PersonGender;
use Iquesters\Foundation\Tests\TestCase;

/** A form's gender is filled in only with what the person saved, and saved only when they tick the box. */
class PersonGenderTest extends TestCase
{
    private const OFFERED = ['male', 'female', 'other'];

    /** @var array<int, string> */
    private array $kept = [];

    protected function tearDown(): void
    {
        PersonGender::storedUsing(null, null);
        parent::tearDown();
    }

    private function store(): object
    {
        PersonGender::storedUsing(fn (object $u) => $this->kept[$u->id] ?? null, function (object $u, string $g) {
            $this->kept[$u->id] = $g;
        });

        return (object) ['id' => 7];
    }

    public function test_the_box_shows_while_nothing_is_saved_and_the_saved_one_is_filled_in_after(): void
    {
        $user = $this->store();
        $this->assertSame([PersonGender::ASK => true], PersonGender::values($user, self::OFFERED));
        $box = collect(PersonGender::fields())->firstWhere('id', PersonGender::SAVE);
        $this->assertSame(['field' => PersonGender::ASK, 'equals' => true], $box['showWhen']);
        $this->assertArrayNotHasKey('default', $box, 'never ticked for them');

        PersonGender::saveFrom($user, ['gender' => 'female', PersonGender::SAVE => '1']);
        $this->assertSame('female', PersonGender::real($user));
        $this->assertSame(['gender' => 'female'], PersonGender::values($user, self::OFFERED));
    }

    public function test_it_is_saved_only_when_ticked_and_only_a_known_answer(): void
    {
        $user = $this->store();
        foreach ([['gender' => 'male'], ['gender' => 'male', PersonGender::SAVE => false], ['gender' => 'M', PersonGender::SAVE => true], [PersonGender::SAVE => true], ['gender' => ['male'], PersonGender::SAVE => true]] as $input) {
            PersonGender::saveFrom($user, $input);
        }
        PersonGender::saveFrom(null, ['gender' => 'male', PersonGender::SAVE => true]);
        $this->assertSame([], $this->kept);
    }

    public function test_an_answer_the_form_does_not_offer_is_neither_filled_in_nor_asked_again(): void
    {
        $user = $this->store();
        $this->kept[7] = 'not_said';
        $this->assertSame([], PersonGender::values($user, self::OFFERED));
        $this->assertSame(['gender' => 'not_said'], PersonGender::values($user, [...self::OFFERED, 'not_said']));
    }

    public function test_without_a_profile_to_keep_it_nothing_is_offered_and_a_failure_never_stops_the_form(): void
    {
        $user = (object) ['id' => 7];
        $this->assertSame([], PersonGender::values($user, self::OFFERED));
        PersonGender::saveFrom($user, ['gender' => 'male', PersonGender::SAVE => true]);

        PersonGender::storedUsing(fn () => throw new \RuntimeException('read'), fn () => throw new \RuntimeException('write'));
        $this->assertNull(PersonGender::real($user));
        PersonGender::saveFrom($user, ['gender' => 'male', PersonGender::SAVE => true]);
        $this->assertNull(PersonGender::real(null));
    }
}
