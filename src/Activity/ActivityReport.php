<?php

namespace Iquesters\Foundation\Activity;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Foundation\Reporting\Report;
use Iquesters\Foundation\Reporting\ReportScope;
use Iquesters\Foundation\Security\TenantAuthorization;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\EntityDefinitions;

/**
 * The whole activity log, drawn by the report module (search, filters, dates, download).
 * Super-admins see everything; an organisation's admin only what was done in the organisations
 * they administer (Reporting\ReportScope, the organisation module's answer).
 */
class ActivityReport extends Report
{
    public const SOURCES = ['host' => 'Host site', 'website' => 'Website', 'app' => 'App', 'api' => 'API', 'job' => 'Background job', 'console' => 'Command'];

    public const ROLES = ['super-admin' => 'Super admin', 'org-admin' => 'Organiser', 'user' => 'Person', 'system' => 'System'];

    public function key(): string
    {
        return 'activity';
    }

    public function title(): string
    {
        return 'Activity';
    }

    public function group(): string
    {
        return 'Activity';
    }

    public function description(): string
    {
        return 'Who did what, and when. Personal details are never kept here.';
    }

    public function icon(): string
    {
        return 'fas fa-clock-rotate-left';
    }

    public function visibleTo(?Authenticatable $user): bool
    {
        return $user !== null && (self::seesAll($user) || ! ReportScope::for($user)->isEmpty());
    }

    /** Everything, with where from (IP address, device): super-admins. */
    public static function seesAll(?Authenticatable $user): bool
    {
        return $user !== null && app(TenantAuthorization::class)->isPlatformAdmin($user);
    }

    /** May this person open this entry? */
    public static function maySee(?Authenticatable $user, Activity $activity): bool
    {
        return self::seesAll($user) || ($user !== null && $activity->organisation_id !== null
            && in_array((int) $activity->organisation_id, ReportScope::for($user)->organisationIds, true));
    }

    public function query(ReportScope $scope): Builder
    {
        $query = DB::table('activities')->leftJoin('users', 'users.id', '=', 'activities.user_id');
        if ($this->hasOrganisations()) {
            $query->leftJoin('organisations', 'organisations.id', '=', 'activities.organisation_id');
        }

        // Entries of no organisation (a sign-in, a setting) are for the super-admin only.
        $all = self::seesAll($scope->user);
        // A super-admin with no organisation chosen in the header: everything (see ReportScope).
        if ($all && $scope->isEmpty()) {
            return $query;
        }

        return $query->where(fn ($q) => $q->whereIn('activities.organisation_id', $scope->organisationIds)
            ->when($all, fn ($q) => $q->orWhereNull('activities.organisation_id')));
    }

    public function dateColumn(): string
    {
        return 'activities.created_at';
    }

    public function dateLabel(): string
    {
        return 'When';
    }

    public function columns(ReportScope $scope): array
    {
        return array_filter([
            'date' => ['label' => 'When', 'type' => 'datetime', 'sql' => 'activities.created_at'],
            'who' => ['label' => 'Who', 'type' => 'text', 'sql' => "COALESCE(users.name, CASE WHEN COALESCE(activities.user_id, 0) = 0 THEN '".Author::SYSTEM_NAME."' ELSE '".Author::ANONYMOUS_NAME."' END)", 'search' => true],
            'role' => ['label' => 'As', 'type' => 'status', 'sql' => 'activities.role', 'options' => $this->plain(self::ROLES)],
            'action' => ['label' => 'What', 'type' => 'status', 'sql' => 'activities.action', 'options' => $this->plain(ActivityLog::texts())],
            'record' => ['label' => 'Record', 'type' => 'status', 'sql' => 'activities.record_type', 'options' => $this->plain(array_map(fn ($d) => $d['label'], EntityDefinitions::all()))],
            'organisation' => $this->hasOrganisations() ? ['label' => 'Organisation', 'type' => 'text', 'sql' => 'organisations.name', 'search' => true] : null,
            'source' => ['label' => 'From', 'type' => 'status', 'sql' => 'activities.source', 'options' => $this->plain(self::SOURCES)],
            'record_uid' => ['label' => 'Record id', 'type' => 'text', 'sql' => 'activities.record_uid', 'search' => true, 'default' => false],
            'request' => self::seesAll($scope->user) ? ['label' => 'Request id', 'type' => 'text', 'sql' => 'activities.request_id', 'search' => true, 'default' => false] : null,
        ]);
    }

    public function filters(ReportScope $scope): array
    {
        $texts = ActivityLog::texts();
        asort($texts);

        return array_filter([
            'action' => ['label' => 'What', 'all' => 'Everything', 'sql' => 'activities.action', 'options' => $texts],
            'role' => ['label' => 'As', 'all' => 'All roles', 'sql' => 'activities.role', 'options' => self::ROLES],
            'source' => ['label' => 'From', 'all' => 'Everywhere', 'sql' => 'activities.source', 'options' => self::SOURCES],
            'organisation' => $this->hasOrganisations() && count($scope->organisationIds) > 1
                ? ['label' => 'Organisation', 'all' => 'All organisations', 'sql' => 'organisations.uid',
                    'options' => DB::table('organisations')->whereIn('id', $scope->organisationIds)->orderBy('name')->pluck('name', 'uid')->all()]
                : null,
        ]);
    }

    public function totals(): array
    {
        return [
            'entries' => ['label' => 'Entries', 'type' => 'number', 'sql' => 'COUNT(*)'],
            'people' => ['label' => 'People', 'type' => 'number', 'sql' => 'COUNT(DISTINCT activities.user_id)'],
        ];
    }

    public function rowId(): ?string
    {
        return 'activities.uid';
    }

    public function detailUrl(string $id): ?string
    {
        return Route::has('activities.show') ? route('activities.show', $id, false) : null;
    }

    private function hasOrganisations(): bool
    {
        static $has = null;

        return $has ??= Schema::hasTable('organisations');
    }

    /** @return array<string, array{0: string, 1: string}> */
    private function plain(array $labels): array
    {
        return array_map(fn (string $label) => [$label, 'plain'], $labels);
    }
}
