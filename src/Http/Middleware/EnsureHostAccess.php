<?php

namespace Iquesters\Foundation\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Security\HostAccess;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\PublicSite;

/**
 * A hosts-only site (FoundationConf host_admins_only): a signed-in person who
 * is not a host (Security\HostAccess: a super-admin or an organisation's admin) may only sign in or
 * out and start hosting (host_open_routes); every other page sends them to
 * Start hosting ("host.start") or to the public site. Guests (the sign-in
 * screens) and the API group are not affected.
 *
 * Someone who works here for a while (HostAccess::workPageOf(): the crew of an event) gets in too,
 * and each page still decides what they may see. On every site that page is their dashboard.
 */
class EnsureHostAccess
{
    public function handle(Request $request, Closure $next)
    {
        $conf = ConfProvider::from(Module::FOUNDATION);
        $user = $request->user();
        if ($user && $request->route()?->getName() === 'dashboard' && $page = HostAccess::workPageOf($user)) {
            return redirect()->to($page);
        }
        if (! $conf->host_admins_only || ! $user || $this->isOpen($request, (string) $conf->host_open_routes)) {
            return $next($request);
        }

        if (HostAccess::isHost($user) || HostAccess::workPageOf($user) !== null) {
            return $next($request);
        }

        $message = 'This site is for admins only.';
        if ($request->expectsJson()) {
            return response()->json(['success' => false, 'message' => $message], 403);
        }
        if (Route::has('host.start')) {
            return redirect()->route('host.start');
        }
        if (PublicSite::isElsewhere()) {
            return redirect()->away(PublicSite::url('/'));
        }
        abort(403, $message);
    }

    private function isOpen(Request $request, string $list): bool
    {
        $name = (string) $request->route()?->getName();
        if ($name === '') {
            return false;
        }
        foreach (array_filter(array_map('trim', explode(',', $list))) as $pattern) {
            if (Str::is($pattern, $name)) {
                return true;
            }
        }

        return false;
    }
}
