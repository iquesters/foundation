<?php

namespace Iquesters\Foundation\Reporting;

/**
 * The few numbers a module shows at the top of its own dashboard (/dashboard/{module}), for
 * the organisations the viewer administers. They work without the report module; with it, a
 * "See the report" link opens reportKey(). Offer them in the module's service provider:
 *
 *     $this->app->tag([CommerceNumbers::class], DashboardNumbers::TAG);
 */
interface DashboardNumbers
{
    public const TAG = 'dashboard-numbers';

    /** The module's name, as in /dashboard/{module}. */
    public function module(): string;

    /**
     * [['label' => 'Sales', 'value' => 1900, 'type' => 'money'|'number', 'note' => 'this month']].
     *
     * @return array<int, array<string, mixed>>
     */
    public function numbers(ReportScope $scope): array;

    /** The report that has the full table, or null. */
    public function reportKey(): ?string;
}
