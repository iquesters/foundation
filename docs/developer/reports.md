# Reports and dashboard numbers

Contracts in `Iquesters\Foundation\Reporting`, so a module can offer reports without depending on the report module:

- `Report` (tag `reports`): a report a module describes; drawn by `iquesters/report` on `/reports/{key}`.
- `DashboardNumbers` (tag `dashboard-numbers`): the few numbers on top of the module's own dashboard (`/dashboard/{module}`, `ModuleDashboardController`), shown with or without the report module; with it, a *See the full report* link.
- `ReportScope`: whose data they read (the organisations the viewer administers, their time zone). The organisation module resolves it (`ReportScope::resolveUsing()`); without it the scope is empty and nothing is shown.
- `Format`: ₹1,900, 1,284.

How to write one: the report module's `docs/developer/adding-a-report.md`.
