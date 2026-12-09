<?php

namespace Iquesters\Foundation\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Tests\TestCase;

/** Times stored in UTC, shown in the viewer's zone: the device's (cookie), else the setting, else UTC. */
class LocalTimeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware('web')->get('/__when', fn () => LocalTime::format(Carbon::parse('2026-12-01 11:41:00', 'UTC'), 'j M Y, g:i A T').' '.LocalTime::zone());
    }

    public function test_the_device_zone_from_the_cookie(): void
    {
        $this->withUnencryptedCookie(LocalTime::COOKIE, 'Asia/Kolkata')->get('/__when')
            ->assertOk()->assertSee('1 Dec 2026, 5:11 PM IST Asia/Kolkata');

        $this->withUnencryptedCookie(LocalTime::COOKIE, 'Europe/London')->get('/__when')
            ->assertSee('1 Dec 2026, 11:41 AM GMT Europe/London');
    }

    public function test_without_the_device_the_setting_then_utc(): void
    {
        $this->get('/__when')->assertSee('1 Dec 2026, 11:41 AM UTC UTC');

        ConfProvider::from(Module::FOUNDATION)->update(['display_timezone' => 'Asia/Kolkata']);
        $this->get('/__when')->assertSee('5:11 PM IST');

        // An older name many browsers still report (Asia/Calcutta = Asia/Kolkata): accepted. Newer
        // time zone data gives the zone back by its current name, so either name may show.
        $shown = $this->withUnencryptedCookie(LocalTime::COOKIE, 'Asia/Calcutta')->get('/__when')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#5:11 PM IST Asia/(Calcutta|Kolkata)#', $shown);

        // Not a real zone in the cookie: ignored.
        $this->withUnencryptedCookie(LocalTime::COOKIE, 'Mars/Base')->get('/__when')->assertSee('5:11 PM IST');
    }

    public function test_a_typed_clock_time_is_read_in_the_display_zone_and_shown_in_the_viewers(): void
    {
        ConfProvider::from(Module::FOUNDATION)->update(['display_timezone' => 'Asia/Kolkata']);
        Route::middleware('web')->get('/__event', fn () => LocalTime::wall('2027-01-03 18:00:00')->format('j M, g:i A T'));

        // Typed as 6:00 PM in India: the same for a viewer in India, 12:30 PM for one in London.
        $this->withUnencryptedCookie(LocalTime::COOKIE, 'Asia/Kolkata')->get('/__event')->assertSee('3 Jan, 6:00 PM IST');
        $this->withUnencryptedCookie(LocalTime::COOKIE, 'Europe/London')->get('/__event')->assertSee('3 Jan, 12:30 PM GMT');
        $this->assertNull(LocalTime::wall(null));
    }

    public function test_each_viewer_gets_their_own_date_format_and_clock(): void
    {
        Route::middleware('web')->get('/__show', fn () => LocalTime::show(Carbon::parse('2027-01-03 12:30:00', 'UTC')).' | '.LocalTime::date('2027-01-03', 'long'));

        // No device, no choice: the app's settings (default 3 Jan 2027, 12-hour).
        $this->get('/__show')->assertSee('3 Jan 2027, 12:30 PM | 3 January 2027');

        // The device (cookie iq_fmt, set by the browser): a US phone, a 24-hour Indian laptop.
        $this->withUnencryptedCookie(LocalTime::COOKIE, 'America/New_York')->withUnencryptedCookie(LocalTime::FORMAT_COOKIE, 'mdy-12')
            ->get('/__show')->assertSee('Jan 3, 2027, 7:30 AM | January 3, 2027');
        $this->withUnencryptedCookie(LocalTime::COOKIE, 'Asia/Kolkata')->withUnencryptedCookie(LocalTime::FORMAT_COOKIE, 'dmy-24')
            ->get('/__show')->assertSee('3 Jan 2027, 18:00');

        // The person's own choice (Settings) wins over the device.
        LocalTime::preferencesUsing(fn () => ['timezone' => 'Europe/London', 'date_format' => 'ymd', 'clock' => '24']);
        try {
            $this->withUnencryptedCookie(LocalTime::COOKIE, 'Asia/Kolkata')->withUnencryptedCookie(LocalTime::FORMAT_COOKIE, 'mdy-12')
                ->get('/__show')->assertSee('2027-01-03, 12:30 | 2027-01-03');
        } finally {
            LocalTime::preferencesUsing(null);
        }
    }

    public function test_a_time_typed_in_a_form_is_stored_in_utc_and_shown_back_in_the_typists_zone(): void
    {
        LocalTime::as(['timezone' => 'Asia/Kolkata'], function () {
            $this->assertSame('2027-01-03 12:30:00', LocalTime::fromInput('2027-01-03T18:00')->format('Y-m-d H:i:s'));
            $this->assertSame('2027-01-03T18:00', LocalTime::toInput(Carbon::parse('2027-01-03 12:30:00', 'UTC')));
        });
        $this->assertNull(LocalTime::fromInput(''));

        // Formatting for someone else (an email): their choice, else their sign-in device; never the
        // device of whoever is acting.
        $this->assertSame('Jan 3, 2027, 7:30 AM', LocalTime::as(['detected_timezone' => 'America/New_York', 'detected_date_format' => 'mdy'], fn () => LocalTime::show(Carbon::parse('2027-01-03 12:30:00', 'UTC'))));
    }

    public function test_the_original_is_untouched_and_empty_gives_the_fallback(): void
    {
        $utc = Carbon::parse('2026-12-01 11:41:00', 'UTC');
        LocalTime::format($utc);
        $this->assertSame('UTC', $utc->tzName);
        $this->assertSame('—', LocalTime::format(null, 'j M Y', '—'));
        $this->assertNull(LocalTime::at(''));
    }
}
