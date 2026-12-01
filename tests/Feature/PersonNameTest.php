<?php

namespace Iquesters\Foundation\Tests\Feature;

use Iquesters\Foundation\Support\PersonName;
use Iquesters\Foundation\Tests\TestCase;

/** A form's "Name" is prefilled only with a real name, not the one guessed at sign-up. */
class PersonNameTest extends TestCase
{
    private function user(string $name, string $email = 'pritam@iquesters.com', ?string $phone = null): object
    {
        return (object) ['name' => $name, 'email' => $email, 'phone' => $phone];
    }

    public function test_a_real_name_is_kept(): void
    {
        $this->assertSame('Pritam Bag', PersonName::real($this->user('Pritam Bag')));          // typed, or from Google
        $this->assertSame('Sourav Das', PersonName::real($this->user('Sourav Das', 'sd1987@gmail.com')));
    }

    public function test_the_guessed_name_is_left_out(): void
    {
        $this->assertNull(PersonName::real($this->user('Pritam')));                                    // from pritam@…
        $this->assertNull(PersonName::real($this->user('Pritam.bag', 'pritam.bag@gmail.com')));        // from pritam.bag@…
        $this->assertNull(PersonName::real($this->user('Sourav Das', 'sourav_das@gmail.com')));       // from sourav_das@…
        $this->assertNull(PersonName::real($this->user('Ttvalumniassociation52', 'ttvalumniassociation52@gmail.com')));
        $this->assertNull(PersonName::real($this->user('pritam@iquesters.com')));                      // the email itself
        $this->assertNull(PersonName::real($this->user('User 0001', '', '+91 98000 00001')));         // from a phone
        $this->assertNull(PersonName::real($this->user('+91 98000 00001', '', '+91 98000 00001')));
        $this->assertNull(PersonName::real($this->user('New User', '')));
        $this->assertNull(PersonName::real($this->user('   ')));
        $this->assertNull(PersonName::real(null));
    }

    public function test_a_name_the_person_confirmed_is_used_even_when_it_looks_like_the_guess(): void
    {
        PersonName::confirmedUsing(fn (object $user) => $user->name === 'Pritam');
        try {
            $this->assertSame('Pritam', PersonName::real($this->user('Pritam')));           // they set "Pritam" themselves
            $this->assertNull(PersonName::real($this->user('pritam@iquesters.com')));      // never an email
        } finally {
            PersonName::confirmedUsing(null);
        }
    }
}
