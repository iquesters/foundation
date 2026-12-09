<?php

namespace Iquesters\Foundation\Tests\Fixtures\Uids;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** A module that moved to UUIDv7 (UidTest registers this namespace): says what it was given. */
class MovedController extends Controller
{
    public function show(Request $request, string $uid)
    {
        return response()->json(['uid' => $uid, 'query' => $request->query(), 'input' => $request->post()]);
    }

    public function token(string $token)
    {
        return response()->json(['token' => $token]);
    }
}
