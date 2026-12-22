<?php

namespace Iquesters\Foundation\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every request, page or API, gets an id: on all its log lines, on the jobs it starts, in the
 * activity log and in the answer (X-Request-ID). A caller's own id is kept when it is a plain one.
 */
class AssignRequestId
{
    public const HEADER = 'X-Request-ID';

    public function handle(Request $request, Closure $next): Response
    {
        $id = (string) $request->headers->get(self::HEADER);
        if (preg_match('/^[A-Za-z0-9_\-]{8,64}$/D', $id) !== 1) {
            $id = 'req_'.now()->timestamp.'_'.Str::random(8);
            $request->headers->set(self::HEADER, $id);
        }
        Context::add('request_id', $id);

        $response = $next($request);
        $response->headers->set(self::HEADER, $id);

        return $response;
    }
}
