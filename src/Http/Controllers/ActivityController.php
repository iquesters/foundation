<?php

namespace Iquesters\Foundation\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Activity\ActivityReport;
use Iquesters\Foundation\Http\Middleware\EnsureAdmin;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Foundation\Reporting\ReportScope;

/** The activity log beside other pages: one entry (from the activity report), and a record's History tab. */
class ActivityController extends Controller
{
    public const PER_PAGE = 20;

    public function show(Request $request, string $uid): View
    {
        $activity = Activity::query()->with(['metas', 'user'])->where('uid', $uid)->first();
        if (! $activity || ! ActivityReport::maySee($request->user(), $activity)) {
            // Refused, and noted, as on any admin page; the same answer when there is no such entry.
            app(EnsureAdmin::class)->handle($request, fn () => abort(404));
        }

        return view('foundation::activities.show', $this->entry($activity, ActivityReport::seesAll($request->user())));
    }

    /**
     * The History tab of a record: what was done to it, newest first, PER_PAGE at a time.
     * An organisation's admin gets only the entries of the organisations they administer, so a
     * record of another one looks like one nothing was done to.
     */
    public function of(Request $request, string $type, string $uid): View
    {
        $user = $request->user();
        if (! app(ActivityReport::class)->visibleTo($user)) {
            app(EnsureAdmin::class)->handle($request, fn () => abort(404));
        }
        $seesAll = ActivityReport::seesAll($user);
        $before = $request->query('before');

        $activities = Activity::query()->with(['metas', 'user'])
            ->where('record_type', $type)->where('record_uid', $uid)
            ->unless($seesAll, fn ($q) => $q->whereIn('organisation_id', ReportScope::for($user)->organisationIds))
            ->when(is_string($before), fn ($q) => $q->where('id', '<', (int) Activity::query()->where('uid', $before)->value('id')))
            ->latest('id')->limit(self::PER_PAGE + 1)->get();
        $page = $activities->take(self::PER_PAGE);

        return view('foundation::activities.history', [
            'entries' => $page->map(fn (Activity $activity) => $this->entry($activity, $seesAll) + ['inHistory' => true]),
            'older' => $activities->count() > self::PER_PAGE
                ? route('activities.of', ['type' => $type, 'uid' => $uid, 'before' => $page->last()->uid], false)
                : null,
            'first' => ! is_string($before),
        ]);
    }

    /** @return array<string, mixed> what the entry's view needs */
    private function entry(Activity $activity, bool $seesAll): array
    {
        return [
            'activity' => $activity,
            'entry' => ActivityLog::describe($activity),
            // Where from (IP address, device) is about the person: super-admins only.
            'seesAll' => $seesAll,
            'role' => ActivityReport::ROLES[$activity->role] ?? $activity->role,
            'source' => ActivityReport::SOURCES[$activity->source] ?? $activity->source,
        ];
    }
}
