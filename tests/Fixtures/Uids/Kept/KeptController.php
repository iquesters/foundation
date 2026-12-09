<?php

namespace Iquesters\Foundation\Tests\Fixtures\Uids\Kept;

use Illuminate\Routing\Controller;

/** A module that still uses ULIDs (not registered): its addresses are left alone. */
class KeptController extends Controller
{
    public function show(string $uid)
    {
        return response()->json(['uid' => $uid]);
    }
}
