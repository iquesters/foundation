<?php

namespace Iquesters\Foundation\Reporting;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\Builder;

/**
 * A report a module offers: what its rows are, its columns, filters, totals and charts. The
 * module only describes it; the report module (iquesters/report) draws every one of them the
 * same way: summary cards, filters, quick filters, totals, charts, the table and downloads.
 *
 * Offer one in the module's service provider; nothing happens without the report module:
 *
 *     $this->app->tag([SalesReport::class], Report::TAG);
 *
 * All SQL here is the module's own (never the visitor's input). `type` of a column or a
 * total: text, number, money, date (a calendar day), datetime (UTC, shown in the viewer's
 * time zone) or status (with `options`: value => [label, tone]; tone: good, wait, bad, off).
 */
abstract class Report
{
    public const TAG = 'reports';

    /** In the address and saved settings, e.g. "sales". Never change it. */
    abstract public function key(): string;

    abstract public function title(): string;

    /** The heading it is listed under, e.g. "Events". */
    abstract public function group(): string;

    public function description(): string
    {
        return '';
    }

    /** A Font Awesome class. */
    public function icon(): string
    {
        return 'fas fa-chart-column';
    }

    /**
     * The rows, with their joins, only of $scope->organisationIds. One result row is one row
     * of the report: join only what can't repeat a row (or the totals count it twice).
     */
    abstract public function query(ReportScope $scope): Builder;

    /** The UTC date and time the date range, the line charts and the default order use. */
    abstract public function dateColumn(): string;

    /** The date range's label, e.g. "Order date". */
    public function dateLabel(): string
    {
        return 'Date range';
    }

    /**
     * key => ['label', 'type', 'sql', 'default' => shown at first (true), 'sortable' (true),
     * 'search' => found by the search box (false), 'options' for a status].
     *
     * @return array<string, array<string, mixed>>
     */
    abstract public function columns(ReportScope $scope): array;

    /**
     * key => ['label', 'all' => "All events", 'sql', 'options' => [value => label]]. Options
     * must come from $scope: a value that isn't one of them is ignored.
     *
     * @return array<string, array<string, mixed>>
     */
    public function filters(ReportScope $scope): array
    {
        return [];
    }

    /**
     * Besides the date ones: [['label' => 'Paid', 'set' => ['status' => 'paid']]].
     *
     * @return array<int, array<string, mixed>>
     */
    public function quickFilters(): array
    {
        return [];
    }

    /**
     * Sums of the filtered rows: key => ['label', 'type' (money, number), 'sql' (an aggregate)].
     *
     * @return array<string, array<string, mixed>>
     */
    public function totals(): array
    {
        return ['rows' => ['label' => 'Rows', 'type' => 'number', 'sql' => 'COUNT(*)']];
    }

    /**
     * The cards at the top, not changed by the filters (up to 3):
     * [['label', 'value', 'type', 'note', 'icon', 'main' => highlighted, 'url', 'action']].
     *
     * @return array<int, array<string, mixed>>
     */
    public function cards(ReportScope $scope): array
    {
        return [];
    }

    /**
     * [['key', 'title', 'type', 'total' => a key of totals(), 'by', 'options']]. type: line
     * (over time; no `by`), bar or donut (by: the SQL to group by; options: value => label or
     * [label, tone]).
     *
     * @return array<int, array<string, mixed>>
     */
    public function charts(): array
    {
        return [];
    }

    /** The SQL of the row's own id, given to detailUrl(); null: rows don't open. */
    public function rowId(): ?string
    {
        return null;
    }

    /** An address that answers with a piece of HTML about one row (shown beside the table). */
    public function detailUrl(string $id): ?string
    {
        return null;
    }

    public function visibleTo(?Authenticatable $user): bool
    {
        return $user !== null;
    }
}
