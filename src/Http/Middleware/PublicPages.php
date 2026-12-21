<?php

namespace Iquesters\Foundation\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Iquesters\Foundation\Support\PublicSite;

/**
 * A module's attendee pages, switched by its own `public_pages` setting:
 * `->middleware('public.pages:event')`. Off: a page opened by link goes to the
 * same path on the public site (old links keep working); anything else, or no
 * public site set, is not found.
 */
class PublicPages
{
    public function handle(Request $request, Closure $next, string $module)
    {
        if (PublicSite::pagesOn($module)) {
            return $next($request);
        }

        if (PublicSite::isElsewhere() && $request->isMethod('GET') && ! $request->expectsJson()) {
            return redirect()->away(PublicSite::url($request->getRequestUri()));
        }

        abort(404);
    }
}
