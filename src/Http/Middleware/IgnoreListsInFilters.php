<?php

namespace Iquesters\Foundation\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every list reads its search, status and sorting from the address as text. A list there
 * (?search[]=x: a changed or broken link) is ignored, instead of stopping the page with an error.
 */
class IgnoreListsInFilters
{
    private const FILTERS = ['search', 'q', 'status', 'sort'];

    public function handle(Request $request, Closure $next): Response
    {
        foreach (self::FILTERS as $name) {
            if (is_array($request->query->all()[$name] ?? null)) {
                $request->query->remove($name);
            }
        }

        return $next($request);
    }
}
