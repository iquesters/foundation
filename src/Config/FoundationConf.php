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

    protected function prepareDefault(BaseConf $default_values)
    {
        $default_values->admin_roles = 'super-admin';
        $default_values->display_timezone = '';
        $default_values->display_date_format = 'dmy';
        $default_values->display_clock = '12';
    }

    protected function rules(): array
    {
        return [
            'admin_roles' => 'string|max:500',
            'display_timezone' => ['nullable', 'string', 'timezone:all'],
            'display_date_format' => 'in:dmy,mdy,dmy_num,mdy_num,ymd',
            'display_clock' => 'in:12,24',
        ];
    }
}
