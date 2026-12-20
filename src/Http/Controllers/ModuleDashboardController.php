<?php

namespace Iquesters\Foundation\Http\Controllers;

use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Iquesters\Foundation\Models\Module;
use Iquesters\Foundation\Models\NavigationItem;
use Iquesters\Foundation\Reporting\DashboardNumbers;
use Iquesters\Foundation\Reporting\ReportScope;

/**
 * A module's dashboard (/dashboard/{module}), the fixed first item of its
 * sidebar. By default it shows the module's few numbers for the organisations
 * the person administers (Reporting\DashboardNumbers, if the module offers
 * them) and lists the module's pages; a module shows its own view instead by
 * setting the module meta "module_dashboard_view" (a view name, given $module,
 * $items and $numbers).
 */
class ModuleDashboardController extends Controller
{
    public function show(string $module)
    {
        $module = Module::with('metas')->where('name', $module)->where('status', 'active')->firstOrFail();
        $user = auth()->user();

        abort_unless($user && ($module->isAccessibleByUser($user) || (method_exists($user, 'hasRole') && $user->hasRole('super-admin'))), 403);

        $items = NavigationItem::with(['children' => fn ($q) => $q->where('status', 'active')])
            ->where('ref_module', $module->id)
            ->whereNull('ref_parent')
            ->where('status', 'active')
            ->where('source', '<>', NavigationItem::SOURCE_SYSTEM)
            ->orderBy('sort')->orderBy('id')
            ->get()
            ->filter(fn (NavigationItem $item) => $item->visibleTo($user))
            ->values();

        $view = $module->getMeta('module_dashboard_view');

        $numbers = $this->numbers($module, $user);

        return view(is_string($view) && View::exists($view) ? $view : 'foundation::modules.dashboard', compact('module', 'items', 'numbers'));
    }

    /** @return array{items: array<int, array<string, mixed>>, currency: string, report: ?string}|null */
    private function numbers(Module $module, $user): ?array
    {
        $scope = ReportScope::for($user);
        if ($scope->isEmpty()) {
            return null;
        }
        foreach (app()->tagged(DashboardNumbers::TAG) as $source) {
            if ($source->module() !== $module->name) {
                continue;
            }
            $key = $source->reportKey();

            return [
                'items' => $source->numbers($scope),
                'currency' => $scope->currency,
                // The full table is in the report module, when it is installed.
                'report' => $key !== null && Route::has('report.show') ? route('report.show', $key) : null,
            ];
        }

        return null;
    }
}
