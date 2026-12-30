<?php

namespace Iquesters\Foundation\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Iquesters\Foundation\Config\FoundationConf;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Security\HostAccess;
use Iquesters\Foundation\Support\BaseConf;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\PublicSite;
use Iquesters\Foundation\Tests\Fixtures\TenantAuthorizationFixture;

/** A hosts-only site (host_admins_only) and module pages switched off (public_pages). */
class HostSiteTest extends TenantAuthorizationFixture
{
    protected function defineRoutes($router): void
    {
        parent::defineRoutes($router);
        Route::middleware('web')->group(function () {
            Route::get('/_host/dashboard', fn () => 'dashboard')->name('dashboard');
            Route::get('/_host/login', fn () => 'login')->name('login');
            Route::get('/_host/data', fn () => response()->json(['ok' => true]))->name('things.data');
            // Foundation has no public_pages setting: always on.
            Route::get('/e/{key}', fn () => 'event page')->middleware('public.pages:foundation');
        });
    }

    private function conf()
    {
        return ConfProvider::from(Module::FOUNDATION);
    }

    public function test_off_by_default_everyone_signed_in_gets_in(): void
    {
        $this->actingAs($this->makeUser())->get('/_host/dashboard')->assertOk()->assertSee('dashboard');
    }

    public function test_hosts_only_lets_super_admins_and_organisation_admins_in(): void
    {
        $this->conf()->host_admins_only = true;

        $this->actingAs($this->makeUser('super-admin'))->get('/_host/dashboard')->assertOk();
        $this->actingAs($this->admin())->get('/_host/dashboard')->assertOk();
    }

    public function test_hosts_only_sends_everyone_else_to_start_hosting_or_the_public_site(): void
    {
        $this->conf()->host_admins_only = true;
        $person = $this->makeUser();
        // Admin as a global role name, but of no organisation, is not a host either.
        $roleOnly = $this->makeUser('admin');

        // No start page and no public site: refused.
        $this->actingAs($person)->get('/_host/dashboard')->assertForbidden();
        $this->actingAs($roleOnly)->get('/_host/dashboard')->assertForbidden();

        $this->conf()->public_site_url = 'https://public.example.test/';
        $this->actingAs($person)->get('/_host/dashboard')->assertRedirect('https://public.example.test/');
        $this->actingAs($person)->getJson('/_host/data')->assertForbidden()->assertJsonPath('success', false);

        Route::middleware('web')->get('/_host/start', fn () => 'start')->name('host.start');
        Route::getRoutes()->refreshNameLookups();
        $this->actingAs($person)->get('/_host/dashboard')->assertRedirect('/_host/start');
        $this->actingAs($person)->get('/_host/start')->assertOk();
    }

    public function test_the_organisation_module_decides_who_administers_an_organisation(): void
    {
        $this->conf()->host_admins_only = true;
        $host = $this->makeUser();
        $orgAdminByTenantTable = $this->admin();

        HostAccess::resolveUsing(fn ($user) => $user->is($host));
        $this->actingAs($host)->get('/_host/dashboard')->assertOk();
        $this->actingAs($orgAdminByTenantTable)->get('/_host/dashboard')->assertForbidden();
        $this->actingAs($this->makeUser('super-admin'))->get('/_host/dashboard')->assertOk();
    }

    public function test_someone_who_works_here_gets_in_and_their_page_is_their_dashboard(): void
    {
        $crew = $this->makeUser();
        HostAccess::resolveWorkPageUsing(fn ($user) => $user->is($crew) ? '/_host/work' : null);
        Route::middleware('web')->get('/_host/work', fn () => 'work');

        // Their dashboard on every site, hosts only or not.
        $this->actingAs($crew)->get('/_host/dashboard')->assertRedirect('/_host/work');
        $this->conf()->host_admins_only = true;
        $this->actingAs($crew)->get('/_host/dashboard')->assertRedirect('/_host/work');
        $this->actingAs($crew)->get('/_host/work')->assertOk();
        $this->actingAs($crew)->getJson('/_host/data')->assertOk();

        // Nobody else, and someone who administers an organisation keeps the site's dashboard.
        $this->actingAs($this->makeUser())->get('/_host/work')->assertForbidden();
        HostAccess::resolveWorkPageUsing(fn () => '/_host/work');
        $this->actingAs($this->admin())->get('/_host/dashboard')->assertOk();

        // Their work is over.
        HostAccess::resolveWorkPageUsing(fn () => null);
        $this->actingAs($crew)->get('/_host/work')->assertForbidden();
    }

    protected function tearDown(): void
    {
        HostAccess::resolveUsing(null);
        HostAccess::resolveWorkPageUsing(null);
        parent::tearDown();
    }

    public function test_hosts_only_keeps_signing_in_and_open_routes_open(): void
    {
        $this->conf()->host_admins_only = true;
        $person = $this->makeUser();

        $this->get('/_host/dashboard')->assertOk(); // a guest: the page's own auth decides
        $this->actingAs($person)->get('/_host/login')->assertOk();

        $this->conf()->host_open_routes = 'login, things.*';
        $this->actingAs($person)->getJson('/_host/data')->assertOk();
    }

    public function test_a_public_page_switched_off_goes_to_the_same_path_on_the_public_site(): void
    {
        $this->assertTrue(PublicSite::pagesOn(Module::FOUNDATION)); // no such setting: on
        $this->get('/e/meet')->assertOk();

        // A module whose public_pages setting is off.
        $off = new class extends FoundationConf
        {
            protected bool $public_pages = false;

            protected function prepareDefault(BaseConf $default_values)
            {
                parent::prepareDefault($default_values);
                $default_values->public_pages = false;
            }
        };
        ConfProvider::register(Module::VENDOR.'pages-off', get_class($off));
        Route::middleware(['web', 'public.pages:pages-off'])->group(function () {
            Route::get('/o/{key}', fn () => 'community page');
            Route::post('/o/{key}', fn () => 'sent');
        });
        // A signed-in attendee page (as the modules declare them: auth outside, public.pages inside).
        Route::middleware(['web', 'auth'])->group(function () {
            Route::middleware('public.pages:pages-off')->get('/events/{uid}', fn () => 'registration');
        });

        $this->get('/o/club?ref=wa')->assertNotFound(); // no public site set
        $this->conf()->public_site_url = 'https://public.example.test';
        $this->get('/o/club?ref=wa')->assertRedirect('https://public.example.test/o/club?ref=wa');
        // An old link opened while signed out goes to the public site, not to this site's sign-in.
        $this->get('/events/E1?register=1')->assertRedirect('https://public.example.test/events/E1?register=1');
        $this->post('/o/club')->assertNotFound();
        $this->assertSame('https://public.example.test/pay/1', PublicSite::url('pay/1'));
        Route::get('/pay/{uid}', fn () => 'pay')->name('pay.show');
        Route::getRoutes()->refreshNameLookups();
        $this->assertSame('https://public.example.test/pay/A1?x=1', PublicSite::route('pay.show', ['uid' => 'A1', 'x' => 1]));
        $this->conf()->public_site_url = '';
        $this->assertSame(url('/pay/A1'), PublicSite::route('pay.show', 'A1'));
    }
}
