<?php

namespace Iquesters\Foundation\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Iquesters\Foundation\Constants\EntityListParams;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every list reads its search, status and sorting from the address as text. A list there
 * (?search[]=x: a changed or broken link) is ignored, instead of stopping the page with an error.
 * The entity APIs' own filters stay: ?status[neq]=deleted (docs/developer/entity-api.md).
 */
class IgnoreListsInFilters
{
    private const FILTERS = ['search', 'q', 'status', 'sort'];

    /** Fields of a record too, so the entity APIs filter by them. */
    private const FIELDS = ['q', 'status'];

    private const OPERATORS = [
        EntityListParams::OP_EQ, EntityListParams::OP_NEQ, EntityListParams::OP_GT, EntityListParams::OP_GTE, EntityListParams::OP_LT,
        EntityListParams::OP_LTE, EntityListParams::OP_LIKE, EntityListParams::OP_STARTS, EntityListParams::OP_ENDS, EntityListParams::OP_IN,
    ];

    public function handle(Request $request, Closure $next): Response
    {
        foreach (self::FILTERS as $name) {
            $value = $request->query->all()[$name] ?? null;
            if (is_array($value) && ! $this->isEntityFilter($request, $name, $value)) {
                $request->query->remove($name);
            }
        }

        return $next($request);
    }

    /** ?status[in]=active,inactive on /api/…/entity/… or /api/…/business-entity/…: an operator with its text. */
    private function isEntityFilter(Request $request, string $name, array $value): bool
    {
        return in_array($name, self::FIELDS, true)
            && $request->is('api/entity/*', 'api/*/entity/*', 'api/business-entity/*', 'api/*/business-entity/*')
            && $value !== []
            && array_diff(array_map('strval', array_keys($value)), self::OPERATORS) === []
            && array_filter($value, 'is_array') === [];
    }
}
