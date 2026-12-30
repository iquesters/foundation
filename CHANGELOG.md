# Changelog

All notable changes to this package are documented here.
Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow [SemVer](https://semver.org/).

## [Unreleased]

### Fixed (30 Dec): after the review
- **A save within a save keeps the organisation that is open** (`EntityScope::alsoIn()`): something a module's rules save themselves, while saving a record of an organisation the person is not in, was refused. Nothing in our modules did this yet.
- **`like`, `starts` and `ends` on a master data column look in the keys** (`status[like]=act`). Before, they compared the text with the id in the table and found nothing, or the wrong rows. `MasterList::savedKeys()` gives a list's ids with their keys.

### Added (29 Dec): someone else's account, and someone outside the organisation
- **`Services\Records\OfOrganisation`**: a module's own rules can let someone save a record of an organisation they are not in (the crew of an event). The rules name that one organisation; it is open for that save only. Rules without it work as before.
- **`HostAccess::resolveWorkPageUsing()`**: a module names the page of someone who administers nothing but works on the site for a while (the crew of an event). `/dashboard` opens that page for them, and a hosts-only site (`host_admins_only`) lets them in; each page still decides what they may see.
- **`Support\Accounts`**: a module asks for the account of a person named by email or mobile number (`Accounts::invite()`); iquesters/user-management finds it or makes one that is not verified. Without that module `Accounts::available()` is false.

### Added (28 Dec): hooks and messages
- **`Support\Hook`**: a module says in one line that something happened (`Hook::fire('event.registration.cancelled', $registration, ['by' => 'organiser'])`), others listen (`Hook::listen()`). Heard once the change is saved, never when it is undone; a listener that fails is logged and stops nothing.
- **`Support\Messages`**: a module declares the messages its people get, with the hook that sends them (`Messages::declare()`). iquesters/notifications sends them; without it nothing is sent, and no module has to ask whether it is installed. See docs/developer/hooks.md.

### Added (28 Dec): business entities and the entity API for module screens
- **A module's own rules** for a business entity or one table (`Services\Records\RecordRules`, `RecordRulesRegistry`): who may save, what is saved, what the history says, what the answer is. `RecordRefused` answers `409` with a `code`. `saved()` may return a `RecordAnswer`: the data and the message people read.
- **A row of a table without a `status` can be deleted** through the entity API where the module's own rules allow it; everywhere else it is refused, as before.
- **`BusinessEntityRecords::save()`** for a module's own code.
- **`"rows": "sent"`** in the link of a list: only the rows sent are changed, `"remove": true` removes one.
- **A status can be a master data id** (a number). The API takes and gives the word; `'lists'` in an entity's seeder names the list, models use `Casts\MasterStatus`, and `MasterList::id()` / `keyOf()` translate. New list `entity_status` (active, inactive, deleted). `deleted` can't be sent as a status (`422`): that is the delete action. A new record without a status is `active`.
- **Locked lists** (`MasterList::define(..., locked: true)`): on the master data screen only the name can change, not the key, and nothing can be added, moved there or deleted.

### Changed (28 Dec)
- **The history of the entity API and of business entities is written by a queued job** (`RecordHistoryJob`), so nobody waits for it. **A queue worker must run**; with `QUEUE_CONNECTION=database` the `jobs` table must exist. A change now has the old and the new value of each field, personal ones hidden. The job isn't limited to someone's organisations; an `organisation_id` in a module's own history is checked while the person is signed in. No entry when nothing changed, and none for the users table (user-management records those).
- **Changed constructors:** `EntityPresenter` takes an `EntitySchemaResolver`, `BusinessEntityRecords` a `RecordSaver` as its last argument. Take them from the container (`app(EntityPresenter::class)`), not with `new`.
- `BusinessEntityRecordSaved` goes out after the outermost transaction committed.
- A row whose status list has no `deleted` is really deleted.
- `HasMetas` works with metas whose status is a master data id.

### Changed (24 Dec): the organisation is chosen only at the top
- **The Activity report has no Organisation filter any more**: with one organisation chosen at the top it shows that one, with *All organisations* every one, and the Organisation column says which.

### Added (22 Dec): updating the database
- **`SchemaHardening::addColumns()`** adds only the columns a table doesn't have yet, so a migration can run again after it stopped halfway. `Testing\StopsMigrations` tests that.

### Fixed (22 Dec): after the review
- **The entity APIs keep their own filters** (`?status[neq]=deleted`, `?status[in]=a,b`): `IgnoreListsInFilters` dropped them.
- **Tables made in the entity builder by an earlier version** lose the foreign keys of `created_by`, `updated_by` and `deleted_by` to users, so 0 (the system) can be saved there.
- **The activity report holds everything for a super-admin** with no organisation chosen.
- **A module whose own update hasn't run yet keeps working:** where `created_by`/`updated_by` still has a foreign key, `Author::fill()` leaves it empty instead of writing 0. A module's seeder does the same for user-interface's `table_schemas` (`Author::systemFor()`).
- **Someone whose account is no longer in the database is shown as *Anonymous*, not as *System*** (record pages, activity report), and the update keeps their id instead of writing 0.
- The entity pages show an unpublished entity's table name again.

### Added (22 Dec): a new version cuts nothing off
- **`Deploying::work('label', fn)`** around long work in one go (an import, a merge): `deploy:remaining` says that it is going on, so the deploy can warn. Nothing waits for it: it is saved whole or not at all.

### Added (22 Dec): a new version doesn't break a payment
- **`deploy:pause`, `deploy:resume`** (`Support\Deploying`), only while the database changes in a way the old version can't work with: new payers wait in line, queued jobs stay in the queue, deadlines read against `Deploying::clock()` stand still and are moved afterwards (`whenOver`). A normal release pauses nothing.

### Fixed (22 Dec): lists
- **An address with a list where a filter is text (`?search[]=x`; also `q`, `status`, `sort`) no longer stops the page with an error**, in every module (`Http\Middleware\IgnoreListsInFilters`): it is ignored.

### Added (22 Dec): History tab
- **The `log_level` setting leaves an errors-only log file as it is**: it changes only the file that has everything.
- **A record's own history** (`GET /activities/of/{table}/{uid}`): what was done to it, by whom and what changed, newest first, 20 at a time. Super-admins see all of it; an organisation's admin only their organisations' entries, without IP address and device.
- An activity entry and its details now have `updated_by` too (the same as `created_by`): an empty one would look like a mistake.

### Added (22 Dec)
- **`ActivityLog::record(..., userId: Author::SYSTEM)` records the system's own action**, also while someone is signed in (no person, IP address or device).

### Changed (22 Dec): 0 = the system (team rule)
- **`created_by` / `updated_by` are a user's id, `0` for the system (a seeder, a job, a visitor not signed in), and empty only when our code forgot to say who**, so a mistake can be found (foundation `Support\Author`). Migration `2026_12_22_000009_foundation_authors_zero_is_system`: the columns are nullable with no default and no foreign key to users, and the rows that were empty, which meant the system, become 0. Models get 0 by themselves when nobody is signed in; rows written with `DB::table` say it (`Author::system()`). Record pages show *System* for 0 and *Not recorded* for an empty one. `SchemaHardening::auditForeignKeys` makes no foreign keys any more. Tables made in the entity builder follow the same rule.

### Added (22 Dec): every log line, also a crash
- **Personal data is masked in every line of every channel** (`Support\LogProcessor`), also those Laravel writes itself. A database error is written without the values that were being saved, and an Indian mobile is masked without its +91 too.
- **Every line carries the request id and the signed-in person's id**, on pages as on the API, and in the jobs a request starts; a job of the scheduler has an id of its own. Pages answer with `X-Request-ID` too (`AssignRequestId`).

### Changed (22 Dec): `GET /api` like every other API
- **`GET /api` goes through the request and response middleware too**: the list of modules is in `response_schema.data.modules`, no longer at the top of the answer.

### Removed (22 Dec)
- **The start-up lines "Registered commands" and "ConfProvider not registered"**, written each time any command started: no use to anyone reading the log.

### Added (22 Dec): how long log files are kept
- **Setting `log_keep_days`** (Modules > Settings > foundation; 180 by default, 0: kept): `logs:prune` deletes older `*.log` / `*.log.gz` files every day, in `storage/logs` and in the folders of `LOG_PRUNE_DIRS` (the web server's logs).

### Added (22 Dec): the activity log for an organisation's admins
- **An organisation's admin sees the activity of the organisations they administer** (report *Activity* and one entry); a super admin still sees everything. The IP address, the device and the request id are for super admins only, and so are entries of no organisation (a sign-in, a setting).
- **Business entities made, changed or deleted are in the activity log** (which parts changed, not the definition itself).

### Added (21 Dec)
- **`Support\PersonGender`**: a person's own gender for prefilling a form, kept in their profile only when they tick *Save my gender to my profile and fill it in next time*. `fields()` adds the tick box under a form's gender question (shown while none is saved), `values()` fills the form in, `saveFrom()` keeps the answer once the form is accepted. user-management says where it is kept.

### Fixed (review, 21 Dec)
- **Upgrading from a version without `navigation_items`**: its migration copies the modules' menus while the uid column is still 26 wide, and failed on 36-character uids. `NavigationSync` uses `Uid::makeFor('navigation_items')`; `makeFor()` remembers only a column that is wide enough, so the same `migrate` run writes UUIDs once the column is widened.

### Fixed (review of #48, 20 Dec)
- **A hosts-only site's refusal message is generic**: "This site is for admins only." (was app-specific wording about hosting, pages and events).

### Fixed (review of #48, 19 Dec)
- **Old links after a rollback.** `Uid::acceptLegacyFor($namespace, $migration)`: a module names its uid upgrade migration, and `ConvertLegacyUids` converts old ULIDs only while that migration has run: not before `migrate`, and not after `migrate:rollback` (the record's uid is its ULID again, and the 301 to the UUID found nothing, cached by the browser). Without a name it works as before. The migrations table is read only for a request that carries an old ULID. Foundation's own controllers name `2026_12_09_000001_foundation_uids_to_uuid7`.
- **Modules can be rolled back in any order.** `UidUpgrade::restoreReferences()` / `restoreJsonKeys()` find each old ULID from `legacy_uid` by the fixed rule, so a reference comes back even when the table it points to was rolled back first.

### Added (19 Dec): reports
- **`Reporting\Report`**: a module describes a report (its rows as a query of the viewer's organisations, the date column, columns with their type: text, number, money, date, datetime or status with coloured labels, filters, quick filters, totals, up to 3 summary cards, charts: line over time, bar, donut, and a row's details link) and tags it `Report::TAG` ('reports'). The report module (`iquesters/report`) draws them all the same way; without it nothing changes.
- **`Reporting\DashboardNumbers`** (tag 'dashboard-numbers'): a module's few numbers at the top of its own dashboard (`/dashboard/{module}`), e.g. *Sales this month*, for the organisations the person administers. They work without the report module; with it, a *See the full report* link opens the module's report.
- **`Reporting\ReportScope`**: whose data a report reads (the organisations, the viewer's time zone); the organisation module answers which organisations (`resolveUsing()`). **`Reporting\Format`**: amounts and counts as people read them (₹1,900).

### Fixed (review of #48, 16 Dec)
- **A menu item that opens a table can be saved before user-interface's schemas move to UUIDv7.** `ConvertLegacyUids` turned every sent `…uid` field into a UUID, also `table_schema_uid`, whose table still had ULIDs, so *Choose an existing table.* always came back. `table_schema_uid` and `form_schema_uid` are now left as sent (user-interface moves them itself); the navigation item form also accepts a table's old id once the schemas have moved.
- Code style (Pint) in 8 files, so the lint check passes.

### Fixed (review of #46, issue #47)
- **Rolling the uid move back puts the links back too.** New `UidUpgrade::restoreReferences()` and `restoreJsonKeys()` undo `references()` and `jsonKeys()` from the converted tables' `legacy_uid` (call them before `restore()`). Foundation's migration `down()` now restores the `entity_uid`s in business entity definitions; user-interface uses them for its schema links.
- **An old ULID still finds a record in the generic entity data API** (`entity/show|update|delete/{table}/{uid}`, and business entity records through it) once its module has moved that table to UUIDv7: a table with `legacy_uid` is looked up by the uid the ULID became.
- **After rolling the uid move back, an old ULID finds its record again** in the generic entity data API: `legacy_uid` stays after a rollback while `uid` holds the ULIDs again, so a ULID found as it is is used as it is (only otherwise turned into its UUID).

### Changed
- **Record ids (`uid`) are UUIDv7** (RFC 9562, time-ordered; e.g. `019b0a6e-4c3f-7d2a-9b1e-5f0c2d8a7e61`) instead of ULIDs. `Support\Uid`: `make()`, `makeFor($table)` (a ULID while another module's table is still 26 wide), `PATTERN` for routes (a UUID or an old ULID), `fromLegacy()`, `normalize()`, `isUuid()`, `isLegacy()`. `Database\UidUpgrade` for each module's upgrade migration: `tables()` (widen to 36, convert, keep the old value in `legacy_uid`), `references()` (a column holding another table's uid), `jsonKeys()` (uids saved in JSON, changed in the text only), `restore()` (down). Middleware `ConvertLegacyUids` (web and api groups): on the routes of modules that say they moved over (`Uid::acceptLegacyFor()`), an old ULID in the address or in a sent `…uid` field becomes its UUID; a page opened by an old link is sent to its new address (301). `token`, `entity_uid` and `data_uid` are left alone. Foundation's own tables (modules, entities, navigations, navigation items, business entities, queues, API logs) are converted by `2026_12_09_000001_foundation_uids_to_uuid7`, and the entity uids in business entity definitions with them. Tables made for entities in the admin are left to their modules; new ones get a 36-wide uid.

### Added
- **`Support\AccountLifecycle`**: what each module does when a person deletes their account or merges two. In its service provider's `boot()` a module registers a `blocker()` (why the account can't be deleted yet, in words for the person), an `eraser()` (blank what identifies the person in its rows and keep the rows) and a `mover()` (move its rows to the kept account; notes such as "both accounts were in one event"). `blockersFor()`, `erase()` and `move()` run them, erasers and movers in one transaction. user-management runs it.
- **A hosts-only site and a separate public site** (e.g. host.shoz.in for hosts, shoz.in for attendees). New settings (FoundationConf): `public_site_url` (where attendees use the product; empty: this app), `host_admins_only` (off by default: a signed-in person who is neither a super-admin nor an organisation's admin can only sign in or out and start hosting; other pages send them to Start hosting, route `host.start`, or the public site; APIs are not affected) and `host_open_routes` (the route names always open).
- `Support\PublicSite`: `url($path)` and `route($name, $params)` for attendee links (the same path on the public site when there is one), `pagesOn($module)`.
- Middleware `public.pages:{module}`: a module's attendee pages switched by that module's own `public_pages` setting; off, a page opened by link redirects to the same path on the public site (old links keep working), anything else is not found. It runs before the sign-in check, so an old link opened while signed out goes to the public site too.
- `Security\HostAccess::isHost($user)`: a super-admin or an organisation's admin; the organisation module answers which organisations (`resolveUsing()`).
- **`PersonPhone::real($user)`** (`Iquesters\Foundation\Support\PersonPhone`): the account's mobile as `[code, number]` for prefilling a form's country code and mobile, only when it is the person's own: verified (signed in with it by code, `phone_verified_at`) or saved by them in Settings (`confirmedUsing()`, registered by user-management); a number an admin typed is not prefilled.
- **`Phone::split($phone)`**: a stored number as `[code, number]`, however it was written (`+919800000001`, `+91 98000 00001`, or no code: the default).

## [2.4.0] – 2026-12-01

### Added
- **`PersonName::real($user)`** (`Iquesters\Foundation\Support\PersonName`): the account's name for prefilling a form's *Name*, or null when it is only the name guessed at sign-up (from the email: `pritam@…` → *Pritam*; from a phone: *User 0001*; or an email or phone itself). `isGuessed($name, $email, $phone)` for the check alone. `confirmedUsing(fn ($user) => bool)`: a name known to be the person's own (user-management registers it) is used even when it looks like the guess; never one with `@`.

## [2.3.1] – 2026-12-01

### Fixed
- **Older time zone names browsers still report are accepted** (e.g. `Asia/Calcutta` for Asia/Kolkata, `Asia/Saigon`): such a device was taken as unknown and shown UTC. `LocalTime::isZone()` now includes them.

## [2.3.0] – 2026-12-01

### Added (dates and times the way each viewer wants)
- **`LocalTime`** (`Iquesters\Foundation\Support\LocalTime`): dates and times in each viewer's own **time zone, date format and clock**. Display only: the database, `app.timezone` and every rule stay as they are.
  - `show($time, $style)`: a moment stored in UTC (registered, paid, submitted). `showWall($time, $style)` / `wall()`: a clock time people typed and stored as typed (an event's start), read in `display_timezone` and shown in the viewer's zone (6:00 PM IST is 12:30 PM in London). `date($date, $style)`: a date on its own (a membership's validity), in the viewer's date format. `format($time, 'Y-m-d H:i')`: a fixed format in the viewer's zone (CSV). `style()`: the PHP format of a style.
  - Styles: `date`, `day` (with weekday), `short` (no year), `long`, `longday`, `time`, `datetime`, `daytime`, `shorttime`.
  - Date formats: `dmy` (3 Jan 2027), `mdy` (Jan 3, 2027), `dmy_num` (03/01/2027), `mdy_num` (01/03/2027), `ymd` (2027-01-03); clock `12` or `24`.
  - Each preference, first that is set: the person's own choice (`preferencesUsing()`, registered by user-management), their device's (cookies `iq_tz` and `iq_fmt`, set by user-interface's app.js), the browser's zone this session, the new settings **`display_timezone`**, **`display_date_format`**, **`display_clock`**, then UTC / `dmy` / 12-hour.
  - `fromInput($typed)`: a time typed in a form (in the typist's zone) as the UTC moment to store; `toInput($utc)`: back as a form value in their zone.
  - `as($preferences, fn)`: format for someone else (an email's recipient): their choice, then what their device had at their last sign-in (`detected_*`), never the device of whoever is acting.
  - The order is now: the person's choice, their device now, their device at their last sign-in (`detected_*`, saved by user-management), the settings, then UTC / `dmy` / 12-hour.
  - `html($time, $style, $withZone)`: a `<time datetime="…Z">` tag. On a visitor's first page (the server doesn't know them yet, `knowsViewer()`), it is marked `data-local` so user-interface's local-time script (added to every page) rewrites it in the browser's own zone and format straight away. Styles `month` and `daynum` added (calendar tiles).
- The `iq_tz` and `iq_fmt` cookies are left unencrypted (the browser writes them). `DateTimeHelper` uses the same zone and format. `POST /timezone` accepts only a real time zone.

## [2.2.0] – 2026-11-28

### Added (mobile numbers of every country)
- **`Phone`** (`Iquesters\Foundation\Support\Phone`), with Google's libphonenumber (`giggsey/libphonenumber-for-php-lite`, new dependency): `isValid($code, $number)` (a mobile number of that country; spaces, dashes and a leading 0 are fine), `format()` (`+91 98000 00001`), `options()` (every country for a select, the usual ones first: India, UAE, USA, Canada, UK, the Gulf…), `codes()`, `countryName()`, `example()`.
- **`MobileNumber` validation rule** (`Iquesters\Foundation\Rules\MobileNumber`): the number must be valid for the country code next to it (`phone` → `phone_code`, `guests.2.phone` → `guests.2.phone_code`), e.g. *Enter a valid India mobile number (e.g. 081234 56789), without the country code.*

### Fixed
- **No "Module constant not found" warning on every request**: the module's conf identifier is guessed from its package name with hyphens as underscores (`user-interface` → `USER_INTERFACE`), and a miss is no longer logged: a module's conf class names its own identifier (e.g. user-interface: `USER_INFE`), so the guess is only a fallback (it logged twice on every request).

### Added
- **Navigation as data** (`docs/developer/navigation.md`):
  - `navigation_items` and `navigation_item_metas` hold each module's sidebar items and, as children, their page tabs;
  - modules declare them (`module_sidebar_menu`, with `children` and `meta`), and seeding or `php artisan navigation:sync` copies them in, keeping admin changes;
  - **Admin → Navigation** (`/navigation-items`): add, edit, reorder (drag), hide and restore items and tabs, with a permission per item;
  - the old sub-menu order screen keeps working.
- **Module dashboards:** every module gets a fixed "Dashboard" item at the top of its sidebar (`/dashboard/{module}`), listing its pages. A module can show its own view (module meta `module_dashboard_view`). Admins can move it, not edit or hide it.
- **Own-page tab:** a sidebar item with tabs gets a fixed tab for its own page. Admins can move it among the tabs; the sidebar item always opens its own page.
- The Job OLD page's tabs (Current, Completed, Failed) are navigation children; the hardcoded `$tabs` arrays of the foundation pages are removed.
- **Business entities:** one record made of several entity tables, e.g. a customer with its address (`has_one`) and its company (`belongs_to`).
  - **Admin builder** at Admin → Business Entities (`/business-entity`, admins only):
    - choose the root entity and linked parts;
    - pick their fields and meta fields;
    - save to generate a form schema (`business-{slug}-form`) and a table schema (`business-{slug}-table`) that use the business entity API in iquesters/user-interface.
  - **Storage:** `business_entities` and `business_entity_metas` tables (migration `2026_11_18_000001`), with the `BusinessEntity` and `BusinessEntityMeta` models.
  - **Definition checks:**
    - `BusinessEntityDefinition` checks the structure, the write order, the link columns and the flat field keys (`{alias}__{field}`);
    - `BusinessEntityDefinitionValidator` checks the definition against the registered entities and their tables. Each part's table always comes from its entity.
  - **Docs:** `docs/developer/business-entities.md`.
- `FormSchemaGenerator::build()` and `TableSchemaGenerator::build()`: generate a schema for any resource (display name, schema entity key, endpoints). `generate(Entity)` output is unchanged.
- **Entity data API, moved here from iquesters/user-interface:** foundation is now the core data module and user-interface keeps presentation.
  - **API:** `/api/foundation/v1/entity/{list|show|store|update|delete}/...` (`DynamicEntityController`) and the new `/api/foundation/v1/business-entity/...` (`BusinessEntityDataController`).
  - **Services:**
    - `Services\Entity\*`: repository, schema resolver, validator, normalizer, scope, presenter, error mapper;
    - `Services\BusinessEntity\BusinessEntityRecords`;
    - `Http\Query\DynamicEntityListQuery` and `ParsesListQuery`;
    - `Constants\EntityListParams` and `Contracts\EntityScopeResolver`.
  - **Business entity records:**
    - one transaction per save, in link order, with link columns filled in automatically;
    - each part is validated with its entity's rules, and all errors are reported together;
    - `entity.{table}.{action}` permission is needed on every part's table;
    - delete soft-deletes the parts the record owns and keeps shared ones.
  - **Docs:** `docs/developer/entity-api.md` and `docs/developer/business-entity-api.md`.
- **Foundation's own `public/` files:** served at `/module-assets/foundation/...` and published to `public/vendor/foundation` with the `laravel-assets` tag (`Support\Assets`).
- **Business entities: all stored Laravel relations** (definition version 2; version 1 is read unchanged):
  - **Types:** `has_one`, `belongs_to`, `morph_one`, `has_many`, `morph_many`, `belongs_to_many`, `morph_to_many`, `morphed_by_many`. `has_*_through` and `morph_to` are not offered, because they have nothing to store.
  - **Modes:** *compose* (rows edited inside the record) or *reference* (points at existing rows, picked in the form).
  - **Lists of rows** (`"{alias}": [...]`): on update the sent list replaces the current rows.
  - **References and pivots:** synced; the new `GET business-entity/options/{slug}/{alias}` lists their choices.
  - **Platform models:** users, roles and permissions can be referenced, e.g. roles through Spatie's `model_has_roles` (`BusinessEntityModels`; modules register their own).
    - An entity over a model's table (e.g. `users`) uses the model's morph class (`App\Models\User`) in morph columns, so a "user with roles" business entity reads and writes the same roles as Spatie.
  - **Extensible:** relation types are `Relations\RelationType` descriptions in `Relations\RelationTypes`; modules add their own with the `business-entity.relation-types` tag.
  - **Configuration only:** every table, column and pivot a link uses must exist. A missing pivot is reported (`InvalidBusinessEntityDefinition::$missingPivots`), never created.
  - **Generated forms:** a `repeater` field for a list of rows; a `select` or `checkbox` field with `optionsFrom.url` for a reference.
- **Business entity builder (#29):**
  - an "Add entity" picker in the UI modal, with entities already used disabled and a primary (root) choice;
  - each relation as a sentence;
  - link, morph and pivot column pickers, with suggestions;
  - a "Needs pivot table" warning with a link to create the pivot entity;
  - a **review step** that checks the definition on the server (`POST /business-entity/check`) and shows the whole structure before saving;
  - `GET /business-entity/columns?table=` for the column pickers.
- **Business entity records name their references:** `"labels": {"roles": ["Admin", "Editor"], "company": "Acme"}`, read from each reference's label column. Record components use it, e.g. a user's roles as badges.
- **Business entity screens, plain language:**
  - **Builder:** a "How it works" guide; numbered sections (Details, Where it appears, Entities and how they link, Review and save); help text under each field and each screens option.
  - **Errors:** problems are listed one per line and named after the part, e.g. "Roles: the link table model_has_roles has no column "user_id" in the link table. Pick one of its columns."
  - **Success messages** say what is ready.
  - **List page:** an "Appears as" column and a friendlier empty state.
- **"Use the form in" can be undone:**
  - The table's own form is remembered and put back when the option is cleared or the business entity is deleted.
  - Regenerating that entity's table keeps the business entity's form.
  - Deleting a business entity also deactivates its generated form and list.
- **Business entity screens:**
  - `output` can be *a form and its own list* (default), *a form only*, or *API only*. "API only" is for a module's own form.
  - **Use the form in** an existing table: that table's Create button and rows open the business entity's form (`use_in_table`).
  - The builder has both options. Definition files take the keys `output` and `use_in_table`.
- Generated forms:
  - `password` and `tel` inputs get their own types; passwords were a plain text field before.
  - A password is required on create; on edit it is left out when blank ("leave blank to keep").
- **Definition files:** `business-entity:export` and `business-entity:sync [path] [--dry-run]`, in `database/business-entities/*.json`, with entities named by table.
- **Events:** `BusinessEntityDefinitionChanged` and `BusinessEntityRecordSaved`.
- **`BusinessEntityService`:** creating, updating, deleting and syncing definitions, shared by the builder and the commands.
- **Schema generation services (#30):**
  - `Services\Schema\EntitySchemaService` generates, stores and re-finds an entity's form and table schemas (moved out of `EntityController`);
  - `Services\Schema\GeneratedSchemaStore` stores generated schemas for entities and business entities;
  - `Support\EntityTableName` provides entity table names;
  - `FormSchemaGenerator::formFields()`, and `build()` takes extra ready-made fields.

### Changed
- **Module APIs accept the web login from the app's own pages.** Sanctum's `EnsureFrontendRequestsAreStateful` is added to every `/api/{module}/{version}` route, so apps no longer need `$middleware->statefulApi()`.
  - Before this, in an app without it, module tables showed "Unauthenticated." and option lists (e.g. Roles) stayed empty.
  - This only applies to requests from Sanctum's stateful domains (with CSRF on writes); token callers are unchanged.
- Requires `laravel/sanctum` `^4.0` (the entity API uses `auth:sanctum`).
- Generated entity form schemas use `/api/foundation/v1/entity/...`. Schemas generated before still work through user-interface's deprecated aliases.
- `EntityController` only handles requests; schema work goes through `EntitySchemaService`.
  - Creating an entity now reuses a generated schema with the same slug (or the same table as its `entity`) instead of creating a duplicate.
  - "Generate table schema" no longer fails when the form schema uid was cached on the entity.

### Fixed
- **Entity fields from the table** (`BaseSeeder` with empty `fields`): a NOT NULL column with a default (e.g. `status`, `source`) or an auto-increment id is no longer marked required, so the entity API doesn't refuse a form that leaves it out ("Source is required"). Re-run the module's seeder to update existing entity definitions.

### Changed (merged Track B security, foundation#38)
- `ensure.admin` and the entity APIs admit only `super-admin`; per-entity permissions grant nothing for now; the generic entity API refuses `users` writes. See `docs/track-b-security.md`.
- **Business entities can save users again** (Admin → Users): `EntityRepository` writes the `users` table through the user model, so its password unit of work runs, and `EntityPermission::allowsThroughModel()` lets platform admins write users that way. The generic entity API still refuses `users` writes.
- Tests moved to the new rules (entity grants, `users` writes, business entities for non-admins).

## [2.0.2] – 2026-11-17

### Fixed
- Master data detail page (`/master-data/{id}`) failed with "Undefined variable $selectNode" (typo for `selectedNode`).

## [2.0.1] – 2026-11-17

### Fixed
- Meta-table hardening migration used MySQL-only `DELETE … JOIN`; the duplicate cleanup is now portable, so fresh installs migrate on SQLite and PostgreSQL too.

## [2.0.0] – 2026-11-17

### Settings engine
- **Breaking:** module settings are stored in a new `module_settings` table (JSON per module, only values that differ from the code defaults) instead of `master_data_metas`. The migration converts existing values; old rows are kept.
- Typed, validated settings: `BaseConf` converts stored values to the declared property types, applies `rules()`, falls back to the default for invalid values (logged), and saves through `update()` (throws `ValidationException`).
- Seeders no longer write settings, so admin changes can't be overwritten; new defaults reach existing installs.
- `isset()` / `??` on settings now see the real value (they always returned the fallback before).
- Nested settings no longer query the database (removes the `No master_data entry found` log noise).
- Admin settings screen with typed inputs, defaults and reset; `conf:encrypt-secrets` works on `module_settings`.

### Housekeeping
- Removed commented-out code and emoji from log messages; added Pint/Larastan (`composer format|lint|analyse`), a test CI workflow (PHP 8.3/8.4 × Laravel 12/13), `.gitattributes`, `SECURITY.md`, `CONTRIBUTING.md`, `UPGRADE.md` and composer metadata.

### Breaking
- Requires PHP 8.3, Laravel 12/13 and spatie/laravel-permission 8.
- Foundation no longer depends on higher-level modules; real dependencies are declared in composer.json.

### Added
- `ensure.admin` middleware (`EnsureAdmin`) guarding admin, entity, config, builder and queue routes; roles from `foundation.admin_roles`.
- Per-entity permissions `entity.{table}.view|create|update|delete` and a sync command.
- Encrypted config secrets (`enc:` prefix) and a command to encrypt existing ones.
- `Support\PackageAsset` for serving module public files safely, preferring published static copies.
- `Support\UserModel` resolves the user model from config.
- `Loggable` trait: static methods, context arrays and a `[Class::method(line)]` prefix.
- Testbench test suite.

### Changed
- Logging across the package uses `Loggable`; request/response logging is one INFO summary per request with details at DEBUG.
- Entity builder keeps validation keys; publishing adds unique keys and audit foreign keys.

### Changed (module APIs)
- **Breaking:** module APIs are served at `/api/{module}/{version}/...` (one version layer), declared in each module's
  `composer.json` (`extra.platform.api`) and registered by `Routing\ModuleApi` from `BaseServiceProvider`.
  Adds `GET /api` (index), `GET /api/{module}/{version}` (status), per-module rate limits/middleware from
  `config/foundation.php` (`api.*`), and `route:cache` support. See `docs/developer/api.md`.
- Removed the old `/api/{platform}/{module}/{version}` router (`ApiRouteServiceProvider`, `PackageDiscovery`,
  `ValidatePlatformVersion`, `platform_versions`, `routes/api.v1.php`, `routes/platform.api.v1.php`) and the
  `api_conf` setting of foundation/user-interface/user-management/organisation (migration removes the stored rows).
  `ApiConf` / `ApiVersion` stay, deprecated, for other modules that still declare them.
- `POST /api/foundation/v1/dispatch-queue`; `/api/dispatch-queue` kept as a deprecated alias.
- `config/foundation.php` is now merged and only holds deploy-time API settings (`api.middleware`, `api.rate_limits`).
- **Breaking:** admin roles moved to the DB conf: `FoundationConf::admin_roles` (`ADMIN_ROLES`, default
  `super-admin,admin`) replaces `config('foundation.admin_roles')` / `FOUNDATION_ADMIN_ROLES` (which was never
  loaded anyway). `super-admin` is always allowed. Use `EnsureAdmin::roles()`.
- Module API route files are named `routes/api.v1.php` (one per version).
- New `Support\ModuleAssets` base: modules' `Assets` classes only declare their slug (asset route, URLs, logo resolution).
- Entity pages show the versioned entity API URLs, keyed by table name (they showed the slug and two endpoints that don't exist).

### Added (module providers)
- `Support\UserModelPatcher`: modules add their traits and fillable fields to the app's `User` model on
  `composer install/update` (idempotent; only edits files inside `app/`).
- `Support\InstallPublisher`: publish a vendor migration/config once (no duplicate timestamped migrations).
- `BaseServiceProvider::onPackageDiscover()` hook for install-time steps.
- `PackageInfo` overrides: `$view_namespace`, `$extra_routes_paths`.

### Performance
- `BaseServiceProvider` builds its `PackageInfo` once per provider (it re-ran folder auto-discovery ~8 times per boot).
- `ConfProvider::from()` reuses one conf instance per module for the request (reset per request / queue job;
  `ConfProvider::forget()` and `clearCache()` drop it). Previously every call rebuilt the conf, costing an
  `information_schema` query and cache reads each time (hundreds per page).
- `BaseConf` checks for the `master_data` table once per process.
- `Module::getForUser()` eager-loads metas; `Module::getMeta()` / `Navigation::getMeta()` use loaded metas.

### Fixed
- `SeederCommand` used an undeclared property (PHP 8.2+ dynamic-property deprecation).
- Admin check runs before route model binding; `LARAVEL_START` guard.
- `/navigations` crashed on an undefined `$tableSchema`.
- `MasterData` meta setters accept a null user id.
- Database: unique meta keys, audit FKs, nullable `master_data.value`.

### Security
- Admin-only routes, authenticated queue API, encrypted secrets, SRI on CDN assets.
- Path traversal in module asset routes (`/vendor/{module}/{path}`).
