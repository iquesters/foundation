<?php

namespace Iquesters\Foundation\Tests\Feature;

use Iquesters\Foundation\Support\PersonPhone;
use Iquesters\Foundation\Support\Phone;
use Iquesters\Foundation\Tests\TestCase;

/** A form's country code and mobile are prefilled only with a number that is the person's own. */
class PersonPhoneTest extends TestCase
{
    private function user(?string $phone, bool $verified = false): object
    {
        return (object) ['phone' => $phone, 'phone_verified_at' => $verified ? now() : null];
    }

    public function test_a_stored_number_splits_into_code_and_number_however_it_was_written(): void
    {
        $this->assertSame(['+91', '98000 00001'], Phone::split('+919800000001'));   // as a sign-in by code stores it
        $this->assertSame(['+91', '98000 00001'], Phone::split('+91 98000 00001')); // as Phone::format writes it
        $this->assertSame(['+91', '98000 00001'], Phone::split('9800000001'));      // no code: the default
        $this->assertSame(['+971', '50 123 4567'], Phone::split('+971501234567'));
        $this->assertSame(['+91', ''], Phone::split(null));
    }

    public function test_a_verified_number_is_prefilled_and_one_typed_by_someone_else_is_not(): void
    {
        $this->assertSame(['+91', '98000 00001'], PersonPhone::real($this->user('+919800000001', verified: true)));
        $this->assertNull(PersonPhone::real($this->user('+919800000001')));   // e.g. typed by an admin
        $this->assertNull(PersonPhone::real($this->user(null, verified: true)));
        $this->assertNull(PersonPhone::real(null));
    }

    public function test_a_number_saved_in_settings_is_prefilled(): void
    {
        PersonPhone::confirmedUsing(fn (object $user) => $user->phone === '+919800000002');
        try {
            $this->assertSame(['+91', '98000 00002'], PersonPhone::real($this->user('+919800000002')));
            $this->assertNull(PersonPhone::real($this->user('+919800000003')));
        } finally {
            PersonPhone::confirmedUsing(null);
        }
    }
}
