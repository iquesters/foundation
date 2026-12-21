<?php

namespace Iquesters\Foundation\Support;

use Iquesters\Foundation\Enums\Module;

/**
 * Where attendees use the product. One app can be both (the default), or a
 * hosts' site can send attendees to a separate public site (FoundationConf
 * public_site_url, e.g. host.shoz.in → shoz.in). Paths are the same on both.
 */
final class PublicSite
{
    /** The public site's address without a trailing slash; '' when it is this app. */
    public static function base(): string
    {
        return rtrim(trim((string) ConfProvider::from(Module::FOUNDATION)->public_site_url), '/');
    }

    /** Attendees use another site than this one. */
    public static function isElsewhere(): bool
    {
        return self::base() !== '';
    }

    /** A link for attendees: on the public site when there is one, else on this app. */
    public static function url(string $path = '/'): string
    {
        $base = self::base();

        return $base === '' ? url($path) : $base.'/'.ltrim($path, '/');
    }

    /**
     * A named route for attendees (an event page, the pay page…): the same path
     * on the public site when there is one, else route() here.
     */
    public static function route(string $name, mixed $parameters = []): string
    {
        return self::isElsewhere()
            ? self::url(route($name, $parameters, false))
            : route($name, $parameters);
    }

    /**
     * Whether a module's attendee pages are served here: its `public_pages`
     * setting (on unless the module has turned it off). $module: "event" or
     * "iquesters/event".
     */
    public static function pagesOn(string $module): bool
    {
        // "event" or "iquesters/event".
        $module = str_contains($module, '/') ? $module : Module::VENDOR.$module;
        if (! ConfProvider::isRegistered($module)) {
            return true;
        }
        $conf = ConfProvider::from($module);
        if (! property_exists($conf, 'public_pages')) {
            return true;
        }

        return $conf->public_pages !== false;
    }
}
