<?php

namespace Iquesters\Foundation\Config;

use Illuminate\Validation\Rule;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\BaseConf;
use Iquesters\Foundation\Support\Phone;

/**
 * Foundation's DB-backed settings (see docs/developer/configuration.md).
 * Its API is declared in composer.json (extra.platform.api); deploy-time API
 * limits are in config/foundation.php.
 */
class FoundationConf extends BaseConf
{
    protected ?string $identifier = Module::FOUNDATION;

    /** Signing in and out, the start-hosting page, error and policy pages, pictures. */
    public const OPEN_ROUTES = 'login,logout,register,password.*,verification.*,auth.*,google.*,terms.accept*,host.start*,profile-image,organisations.logo,organisations.cover,organisations.policy,ui.privacy,ui.terms';

    /**
     * Deprecated compatibility setting; cannot grant platform authority.
     * EnsureAdmin admits only super-admin. Tenant admin uses explicit roles.
     */
    protected string $admin_roles;

    /**
     * The time zone times are shown in when the viewer's device hasn't said
     * (emails, a first visit), e.g. "Asia/Kolkata". Empty: app.timezone (UTC).
     * Display only: storage stays UTC. See Support\LocalTime.
     */
    protected string $display_timezone;

    /**
     * How dates and times are shown when neither the person (Settings) nor their
     * device has said: dmy (3 Jan 2027) | mdy (Jan 3, 2027) | dmy_num (03/01/2027)
     * | mdy_num (01/03/2027) | ymd (2027-01-03); clock 12 | 24.
     */
    protected string $display_date_format;

    protected string $display_clock;

    /**
     * Where attendees use the product, e.g. "https://shoz.in", when it is another
     * site than this one. Attendee links (emails, shares) point there, and a
     * module page switched off with its own `public_pages` setting redirects
     * there (same path). Empty: this app is the public site.
     */
    protected string $public_site_url;

    /**
     * This site is for hosts only: a signed-in person who is neither a
     * super-admin nor an admin of an organisation can't use its pages; they go
     * to Start hosting (route "host.start", when a module offers it) or to the
     * public site. Sign-in pages and host_open_routes stay open; APIs are not
     * affected. Default off (everyone, as before).
     */
    protected bool $host_admins_only;

    /**
     * Route names open to everyone signed in when host_admins_only is on,
     * comma-separated; "name.*" matches a group.
     */
    protected string $host_open_routes;

    /**
     * The lowest level written to the log: auto (debug lines only with APP_DEBUG on) |
     * debug | info | notice | warning | error. Set "debug" for a while to look into a
     * problem on a live server, then back to auto. See Support\LogLevel.
     */
    protected string $log_level;

    /** The country code a mobile number field starts with, e.g. "+91". */
    protected string $default_country_code;

    /** The activity log: entries are deleted after this many days (activity:prune). 0: kept. */
    protected int $activity_days;

    /** The IP address and device of an entry: deleted earlier, after this many days. 0: kept. */
    protected int $activity_device_days;

    /**
     * Log files (the app's and the web server's) are deleted after this many days (logs:prune).
     * India's CERT-In rules ask for 180. 0: kept.
     */
    protected int $log_keep_days;

    protected function prepareDefault(BaseConf $default_values)
    {
        $default_values->admin_roles = 'super-admin';
        $default_values->display_timezone = '';
        $default_values->display_date_format = 'dmy';
        $default_values->display_clock = '12';
        $default_values->public_site_url = '';
        $default_values->host_admins_only = false;
        $default_values->host_open_routes = self::OPEN_ROUTES;
        $default_values->log_level = 'auto';
        $default_values->default_country_code = '+91';
        $default_values->activity_days = 0;
        $default_values->activity_device_days = 0;
        $default_values->log_keep_days = 180;
    }

    protected function rules(): array
    {
        return [
            'admin_roles' => 'string|max:500',
            'display_timezone' => ['nullable', 'string', 'timezone:all'],
            'display_date_format' => 'in:dmy,mdy,dmy_num,mdy_num,ymd',
            'display_clock' => 'in:12,24',
            'public_site_url' => ['nullable', 'string', 'url:http,https', 'max:255'],
            'host_admins_only' => 'boolean',
            'host_open_routes' => 'nullable|string|max:2000',
            'log_level' => 'in:auto,debug,info,notice,warning,error',
            'default_country_code' => ['string', Rule::in(Phone::codes())],
            'activity_days' => 'integer|min:0|max:36500',
            'activity_device_days' => 'integer|min:0|max:36500',
            'log_keep_days' => 'integer|min:0|max:36500',
        ];
    }
}
