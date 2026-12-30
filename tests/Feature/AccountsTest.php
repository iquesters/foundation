<?php

namespace Iquesters\Foundation\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Iquesters\Foundation\Support\Accounts;
use Iquesters\Foundation\Tests\TestCase;

/** A module asks for the account of someone named by email or mobile; user-management answers. */
class AccountsTest extends TestCase
{
    protected function tearDown(): void
    {
        Accounts::using(null, null);
        parent::tearDown();
    }

    public function test_without_a_module_that_makes_accounts_nobody_can_be_named(): void
    {
        Accounts::using(null, null);

        $this->assertFalse(Accounts::available());
        $this->assertSame('', Accounts::maskedAddress((object) ['email' => 'ravi@example.test']));
        $this->expectException(\LogicException::class);
        Accounts::invite('ravi@example.test', 'Ravi');
    }

    public function test_the_registered_module_is_asked(): void
    {
        $account = new class extends Model {};
        Accounts::using(
            fn (string $identifier, string $name) => $account->forceFill(['email' => $identifier, 'name' => $name]),
            fn (object $user) => substr($user->email, 0, 2).'**',
        );

        $this->assertTrue(Accounts::available());
        $this->assertSame('Ravi', Accounts::invite('ravi@example.test', 'Ravi')->name);
        $this->assertSame('ra**', Accounts::maskedAddress($account));
        $this->assertSame('', Accounts::maskedAddress(null));
    }

    public function test_an_account_is_verified_once_its_email_or_mobile_was_proved(): void
    {
        $this->assertFalse(Accounts::isVerified(null));
        $this->assertFalse(Accounts::isVerified((object) ['email_verified_at' => null, 'phone_verified_at' => null]));
        $this->assertTrue(Accounts::isVerified((object) ['email_verified_at' => now(), 'phone_verified_at' => null]));
        $this->assertTrue(Accounts::isVerified((object) ['email_verified_at' => null, 'phone_verified_at' => now()]));
    }
}
