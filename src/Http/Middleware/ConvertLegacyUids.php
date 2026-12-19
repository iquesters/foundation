<?php

namespace Iquesters\Foundation\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Iquesters\Foundation\Support\Uid;

/**
 * Old links keep working after the move from ULIDs to UUIDv7 (see Support\Uid).
 *
 * On the routes of a module that has moved over (Uid::acceptLegacyFor(), while its upgrade
 * migration has run: not before it, not after a rollback), an old ULID in the
 * address (a route parameter or a query value) or in a sent field named `…uid` / `…uids`
 * becomes the uid it was converted to. A page opened by an old link (GET, not an API call)
 * is sent to its new address (301), so the browser, bookmarks and search engines learn it;
 * anything else (API calls from an older app, forms sent from a page opened before the
 * update) carries on with the values converted in place.
 *
 * Left as they are: `token` parameters (not record ids), the search box (`q`, `search`),
 * `entity_uid` / `data_uid` (a record of any entity's table, which may still use ULIDs) and
 * `table_schema_uid` / `form_schema_uid` (user-interface's schemas: that module moves them over
 * on its own, and until it has, they are still ULIDs; see Uid::makeFor()).
 */
class ConvertLegacyUids
{
    private const SKIP = ['token', 'q', 'search', 'entity_uid', 'data_uid', 'table_schema_uid', 'form_schema_uid'];

    public function handle(Request $request, Closure $next)
    {
        $route = $request->route();
        if (! $route instanceof Route) {
            return $next($request);
        }

        // What would change; nothing is changed yet.
        $parameters = [];
        foreach ($route->parameters() as $name => $value) {
            if (! in_array($name, self::SKIP, true) && Uid::isLegacy($value)) {
                $parameters[$name] = $value;
            }
        }
        $query = $request->query->all();
        $newQuery = $this->convertValues($query, true);
        $sent = $request->isMethod('GET') || $request->isMethod('HEAD')
            ? []
            : ($request->isJson() ? $request->json()->all() : $request->request->all());
        $converted = $this->convertValues($sent, false);

        // No old ULID, or a module that doesn't convert them (now): as it is. Checked last, as
        // it may ask the database whether the module's upgrade migration has run.
        if (($parameters === [] && $newQuery === $query && $converted === $sent)
            || ! Uid::acceptsLegacy($route->getControllerClass())) {
            return $next($request);
        }

        $path = $request->getPathInfo();
        foreach ($parameters as $name => $value) {
            $uid = Uid::fromLegacy($value);
            $route->setParameter($name, $uid);
            $path = preg_replace('#(?<=/)'.preg_quote($value, '#').'(?=/|\.|$)#', $uid, $path, 1);
        }
        $changed = $parameters !== [] || $newQuery !== $query;
        if ($newQuery !== $query) {
            $request->query->replace($newQuery);
        }

        if ($changed && $request->isMethod('GET') && ! $this->isApi($request)) {
            $url = $request->getSchemeAndHttpHost().$request->getBaseUrl().$path;
            if ($newQuery !== []) {
                $url .= '?'.http_build_query($newQuery);
            }

            return redirect()->to($url, 301);
        }

        if ($converted !== $sent) {
            $request->merge($converted);
        }

        return $next($request);
    }

    /**
     * Old ULIDs in the values: in the query, any value (but the skipped keys); in sent fields,
     * only those named `…uid` or `…uids` (and lists under them), so free text is never changed.
     */
    private function convertValues(array $values, bool $anyKey, bool $underUidKey = false): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && in_array($key, self::SKIP, true)) {
                continue;
            }
            $isUidKey = $underUidKey || (is_string($key) && preg_match('/uids?$/i', $key) === 1);
            if (is_array($value)) {
                $values[$key] = $this->convertValues($value, $anyKey, $isUidKey);
            } elseif (($anyKey || $isUidKey) && Uid::isLegacy($value)) {
                $values[$key] = Uid::fromLegacy($value);
            }
        }

        return $values;
    }

    private function isApi(Request $request): bool
    {
        return $request->expectsJson() || $request->is('api/*');
    }
}
