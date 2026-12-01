<?php

namespace Iquesters\Foundation\Support;

use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Http\Request;
use Iquesters\Foundation\Enums\Module;
use Throwable;

/**
 * Dates and times shown the way each viewer wants: in their time zone and
 * their date and clock format. Display only: the database, app.timezone and
 * every rule stay as they are.
 *
 * Each preference (time zone, date format, clock), first that is set:
 *  1. the person's own choice (Settings; registered by user-management with
 *     preferencesUsing());
 *  2. their device's now, which the browser stores in cookies on every page
 *     (user-interface's app.js): iq_tz "Asia/Kolkata", iq_fmt "dmy-12" (and the
 *     zone the browser reported this session);
 *  3. what their device had at their last sign-in (saved by user-management):
 *     emails, a new device's first page;
 *  4. the app's settings (foundation display_timezone, display_date_format,
 *     display_clock);
 *  5. app.timezone (UTC), "dmy", 12-hour.
 * as($preferences, fn) formats for someone else (an email's recipient): their
 * choice, then their sign-in device, never the device of whoever is acting.
 *
 * Two kinds of times:
 *  - show(): a moment stored in UTC (registered, paid, submitted, last login);
 *  - showWall(): a clock time people typed, stored as typed in the display zone
 *    (an event's start): read in that zone, shown in the viewer's
 *    (6:00 PM in India is 12:30 PM in London).
 * Dates on their own (a membership's validity) have no time of day: date().
 *
 *     LocalTime::show($order->created_at)                 // "3 Jan 2027, 6:00 PM" / "Jan 3, 2027, 18:00"
 *     LocalTime::show($payment->created_at, 'date')
 *     LocalTime::showWall($event->starts_at, 'daytime')   // "Sun, 3 Jan 2027 · 6:00 PM"
 *     $carbon->format(LocalTime::style('time'))           // a Carbon already in the viewer's zone
 */
class LocalTime
{
    public const COOKIE = 'iq_tz';

    public const FORMAT_COOKIE = 'iq_fmt';

    /** Date formats: key => example (for the Settings select). */
    public const DATE_FORMATS = [
        'dmy' => '3 Jan 2027',
        'mdy' => 'Jan 3, 2027',
        'dmy_num' => '03/01/2027',
        'mdy_num' => '01/03/2027',
        'ymd' => '2027-01-03',
    ];

    public const CLOCKS = ['12' => '12-hour (6:00 PM)', '24' => '24-hour (18:00)'];

    /** Style => [dmy, mdy, dmy_num, mdy_num, ymd] date parts (PHP date format). */
    private const DATE_STYLES = [
        'date' => ['j M Y', 'M j, Y', 'd/m/Y', 'm/d/Y', 'Y-m-d'],
        'day' => ['D, j M Y', 'D, M j, Y', 'D, d/m/Y', 'D, m/d/Y', 'D, Y-m-d'],
        'short' => ['j M', 'M j', 'd/m', 'm/d', 'm-d'],
        'long' => ['j F Y', 'F j, Y', 'd/m/Y', 'm/d/Y', 'Y-m-d'],
        'longday' => ['l, j F', 'l, F j', 'l, d/m', 'l, m/d', 'l, m-d'],
    ];

    private const ORDER = ['dmy', 'mdy', 'dmy_num', 'mdy_num', 'ymd'];

    /**
     * @var (callable(): array{timezone?: ?string, date_format?: ?string, clock?: ?string,
     *      detected_timezone?: ?string, detected_date_format?: ?string, detected_clock?: ?string})|null
     */
    private static $preferences = null;

    /** Set by as(): the person being formatted for (an email's recipient). */
    private static ?array $as = null;

    /**
     * The signed-in person's preferences (user-management registers this): a
     * callable returning their own choices (timezone, date_format, clock; empty =
     * automatic) and what their device had at their last sign-in
     * (detected_timezone, detected_date_format, detected_clock).
     */
    public static function preferencesUsing(?callable $resolver): void
    {
        self::$preferences = $resolver;
    }

    /** The viewer's time zone, e.g. "Asia/Kolkata". */
    public static function zone(): string
    {
        return self::pick('timezone', fn ($v) => self::isZone($v), config('app.timezone', 'UTC'), 'UTC');
    }

    /** The viewer's date format: dmy | mdy | dmy_num | mdy_num | ymd. */
    public static function dateFormat(): string
    {
        return self::pick('date_format', fn ($v) => is_string($v) && isset(self::DATE_FORMATS[$v]), null, 'dmy');
    }

    /** The viewer's clock: "12" or "24". */
    public static function clock(): string
    {
        return self::pick('clock', fn ($v) => in_array((string) $v, ['12', '24'], true), null, '12');
    }

    /**
     * First valid value: the person's own choice; their device now (not when
     * formatting for someone else); what their device had at their last sign-in;
     * the app's setting; then the given defaults.
     */
    private static function pick(string $key, callable $valid, ?string $appDefault, string $default): string
    {
        $preferences = self::$as ?? self::own();
        $candidates = [$preferences[$key] ?? null];
        if (self::$as === null) {
            $candidates = [...$candidates, ...self::device($key)];
        }
        $candidates[] = $preferences['detected_'.$key] ?? null;
        $candidates[] = self::setting('display_'.$key);
        $candidates[] = $appDefault;

        foreach ($candidates as $value) {
            if ($value !== null && $value !== '' && $valid($value)) {
                return (string) $value;
            }
        }

        return $default;
    }

    /**
     * The PHP date format of a style, in the viewer's date format and clock:
     * date, day (with weekday), short (no year), long (month in full), longday,
     * time, datetime, daytime (weekday, date · time), shorttime (no year).
     */
    public static function style(string $style = 'datetime'): string
    {
        $index = array_search(self::dateFormat(), self::ORDER, true) ?: 0;
        $time = self::clock() === '24' ? 'H:i' : 'g:i A';

        return match ($style) {
            'month' => 'M',
            'daynum' => 'j',
            'time' => $time,
            'datetime' => self::DATE_STYLES['date'][$index].', '.$time,
            'daytime' => self::DATE_STYLES['day'][$index].' · '.$time,
            'shorttime' => self::DATE_STYLES['short'][$index].', '.$time,
            default => self::DATE_STYLES[$style][$index] ?? self::DATE_STYLES['date'][$index],
        };
    }

    /** A moment stored in UTC, in the viewer's zone (a copy), or null. */
    public static function at(string|DateTimeInterface|null $time): ?Carbon
    {
        if ($time === null || $time === '') {
            return null;
        }
        try {
            return Carbon::parse($time)->setTimezone(self::zone());
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * A clock time people typed (an event's start), stored as typed in the
     * display zone: read in that zone, in the viewer's zone (a copy), or null.
     */
    public static function wall(string|DateTimeInterface|null $time): ?Carbon
    {
        if ($time === null || $time === '') {
            return null;
        }
        try {
            $clock = $time instanceof DateTimeInterface ? $time->format('Y-m-d H:i:s') : (string) $time;

            return Carbon::parse($clock, self::typedZone())->setTimezone(self::zone());
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * A time typed in a form (e.g. "2027-01-03T18:00", in the viewer's own zone),
     * as the UTC moment to store. Null when empty or not a time.
     */
    public static function fromInput(?string $typed): ?Carbon
    {
        if ($typed === null || trim($typed) === '') {
            return null;
        }
        try {
            return Carbon::parse($typed, self::zone())->utc();
        } catch (Throwable $e) {
            return null;
        }
    }

    /** A stored UTC moment as a form's datetime-local value, in the viewer's zone ("2027-01-03T18:00"). */
    public static function toInput(string|DateTimeInterface|null $time): ?string
    {
        return self::at($time)?->format('Y-m-d\TH:i');
    }

    /**
     * Work as if a given person were viewing, for something they will read
     * elsewhere (an email): their own choices and the zone detected at their
     * last sign-in, then the app's settings. The device of whoever is acting
     * now is not used.
     *
     *     LocalTime::as(TimePreferences::forUser($recipient), fn () => LocalTime::show($event->starts_at, 'daytime'))
     */
    public static function as(array $preferences, callable $callback): mixed
    {
        $previous = self::$as;
        self::$as = $preferences;
        try {
            return $callback();
        } finally {
            self::$as = $previous;
        }
    }

    /**
     * Whether the server already knows how this viewer wants times: their own
     * choice, their device's cookie, or (signed in) their device at sign-in.
     * Not on a visitor's very first page.
     */
    public static function knowsViewer(): bool
    {
        if (self::$as !== null) {
            return true;
        }
        $own = self::own();
        if (($own['timezone'] ?? null) || ($own['detected_timezone'] ?? null)) {
            return true;
        }

        return collect(self::device('timezone'))->contains(fn ($zone) => self::isZone($zone));
    }

    /**
     * A moment as HTML: <time datetime="2027-01-03T12:30:00Z">Sun, 3 Jan 2027 · 6:00 PM</time>,
     * shown in the viewer's zone and format. When the server doesn't know the viewer
     * yet (a visitor's first page), it is marked so user-interface's local-time
     * script (public/js/local-time.js, added to every page) rewrites it in the
     * browser's own zone and format straight away.
     * Escaped; print it with {!! !!}.
     */
    public static function html(string|DateTimeInterface|null $time, string $style = 'datetime', bool $withZone = false, string $fallback = ''): string
    {
        $local = self::at($time);
        if (! $local) {
            return e($fallback);
        }
        $text = $local->format(self::style($style).($withZone ? ' T' : ''));
        $marks = self::knowsViewer() ? '' : ' data-local="'.e($style).'"'.($withZone ? ' data-zone' : '');

        return '<time datetime="'.e($local->copy()->utc()->format('Y-m-d\TH:i:s\Z')).'"'.$marks.'>'.e($text).'</time>';
    }

    /** A moment stored in UTC, shown in the viewer's zone and format. */
    public static function show(string|DateTimeInterface|null $time, string $style = 'datetime', string $fallback = ''): string
    {
        return self::at($time)?->format(self::style($style)) ?? $fallback;
    }

    /** A typed clock time (an event's start), shown in the viewer's zone and format. */
    public static function showWall(string|DateTimeInterface|null $time, string $style = 'datetime', string $fallback = ''): string
    {
        return self::wall($time)?->format(self::style($style)) ?? $fallback;
    }

    /** A date on its own (no time of day: a membership's validity), in the viewer's date format. */
    public static function date(string|DateTimeInterface|null $date, string $style = 'date', string $fallback = ''): string
    {
        if ($date === null || $date === '') {
            return $fallback;
        }
        try {
            return Carbon::parse($date instanceof DateTimeInterface ? $date->format('Y-m-d') : $date)->format(self::style($style));
        } catch (Throwable $e) {
            return $fallback;
        }
    }

    /** A moment formatted with an explicit PHP format, in the viewer's zone (e.g. CSV: 'Y-m-d H:i'). */
    public static function format(string|DateTimeInterface|null $time, string $format = 'Y-m-d H:i', string $fallback = ''): string
    {
        return self::at($time)?->format($format) ?? $fallback;
    }

    /** The zone's short name for that moment, e.g. "IST", "GMT". */
    public static function abbreviation(string|DateTimeInterface|null $time = null): string
    {
        return (self::at($time ?? now()) ?? now())->format('T');
    }

    /** The zone people type clock times in: display_timezone, else app.timezone. */
    public static function typedZone(): string
    {
        $zone = self::setting('display_timezone');
        if (self::isZone($zone)) {
            return $zone;
        }

        return self::isZone(config('app.timezone')) ? config('app.timezone') : 'UTC';
    }

    /**
     * A real time zone, including the older names browsers and phones still
     * report (e.g. "Asia/Calcutta" for Asia/Kolkata, "Asia/Saigon").
     */
    public static function isZone(mixed $zone): bool
    {
        return is_string($zone) && $zone !== '' && in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true);
    }

    /**
     * What this device says now: its time zone (cookie iq_tz, then the zone the
     * browser reported this session) or its date format / clock (cookie iq_fmt,
     * "dmy-12").
     *
     * @return array<int, ?string>
     */
    public static function device(string $key): array
    {
        $request = self::request();
        if (! $request) {
            return [];
        }
        if ($key === 'timezone') {
            $values = [$request->cookie(self::COOKIE) ?: ($_COOKIE[self::COOKIE] ?? null)];
            try {
                if ($request->hasSession()) {
                    $values[] = $request->session()->get('timezone');
                }
            } catch (Throwable $e) {
            }

            return $values;
        }
        $parts = explode('-', (string) ($request->cookie(self::FORMAT_COOKIE) ?: ($_COOKIE[self::FORMAT_COOKIE] ?? '')), 2);

        return [$key === 'date_format' ? ($parts[0] ?? null) : ($parts[1] ?? null)];
    }

    /** The signed-in person's preferences (choices and detected), read once per request. */
    private static function own(): array
    {
        if (! self::$preferences) {
            return [];
        }
        $request = self::request();
        try {
            if ($request && $request->attributes->has('iq_time_preferences')) {
                return (array) $request->attributes->get('iq_time_preferences');
            }
            $preferences = (array) (call_user_func(self::$preferences) ?? []);
            $request?->attributes->set('iq_time_preferences', $preferences);

            return $preferences;
        } catch (Throwable $e) {
            return [];
        }
    }

    private static function setting(string $key): ?string
    {
        try {
            $value = trim((string) ConfProvider::from(Module::FOUNDATION)->{$key});

            return $value !== '' ? $value : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function request(): ?Request
    {
        try {
            return app()->bound('request') ? request() : null;
        } catch (Throwable $e) {
            return null;
        }
    }
}
