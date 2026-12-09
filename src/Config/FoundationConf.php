<?php

namespace Iquesters\Foundation\Config;

use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\BaseConf;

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

    protected function prepareDefault(BaseConf $default_values)
    {
        $default_values->admin_roles = 'super-admin';
        $default_values->display_timezone = '';
        $default_values->display_date_format = 'dmy';
        $default_values->display_clock = '12';
        $default_values->public_site_url = '';
        $default_values->host_admins_only = false;
        $default_values->host_open_routes = self::OPEN_ROUTES;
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
        ];
    }
}
