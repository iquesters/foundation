<?php

namespace Iquesters\Foundation;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Contracts\Log\ContextLogProcessor;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Activity\ActivityReport;
use Iquesters\Foundation\Constants\EntityStatus;
use Iquesters\Foundation\Http\Controllers\BusinessEntityController;
use Iquesters\Foundation\Http\Controllers\EntityController;
use Iquesters\Foundation\Http\Controllers\NavigationController;
use Iquesters\Foundation\Http\Controllers\NavigationItemController;
use Iquesters\Foundation\Http\Middleware\AssignRequestId;
use Iquesters\Foundation\Http\Middleware\ConvertLegacyUids;
use Iquesters\Foundation\Http\Middleware\EnsureActiveAccount;
use Iquesters\Foundation\Http\Middleware\EnsureAdmin;
use Iquesters\Foundation\Http\Middleware\EnsureHostAccess;
use Iquesters\Foundation\Http\Middleware\IgnoreListsInFilters;
use Iquesters\Foundation\Http\Middleware\PublicPages;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Foundation\Models\ActivityMeta;
use Iquesters\Foundation\Reporting\Report;
use Iquesters\Foundation\Services\Entity\EntitySchemaResolver;
use Iquesters\Foundation\Services\Records\RecordRulesRegistry;
use Iquesters\Foundation\Support\AccountLifecycle;
use Iquesters\Foundation\Support\Assets;
use Iquesters\Foundation\Support\BusinessEntity\BusinessEntityModels;
use Iquesters\Foundation\Support\BusinessEntity\Relations\RelationTypes;
use Iquesters\Foundation\Support\Deploying;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\LogProcessor;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Support\Messages;
use Iquesters\Foundation\Support\PersonGender;
use Iquesters\Foundation\Support\Phone;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\System\Http\Middleware\RequestMiddleware;
use Iquesters\Foundation\System\Http\Middleware\ResponseMiddleware;
use Iquesters\Foundation\System\Providers\BaseServiceProvider;

/**
 * Routes, views, migrations, commands, middleware aliases and the conf are
 * auto-loaded by BaseServiceProvider (see Package\FoundationPackageInfo).
 */
class FoundationServiceProvider extends BaseServiceProvider
{
    public function register(): void
    {
        parent::register();

        // Code-level settings with no DB equivalent (admin roles, API limits).
        $this->mergeConfigFrom(__DIR__.'/../config/foundation.php', 'foundation');

        // Entity API: table introspection is memoized per request.
        $this->app->scoped(EntitySchemaResolver::class);

        // Business entities: link types (modules add more with the tag) and referenceable models.
        $this->app->singleton(RelationTypes::class, fn ($app) => new RelationTypes($app->tagged(RelationTypes::TAG)));
        $this->app->singleton(BusinessEntityModels::class);
        // Their rules, and those of a table of the entity API (modules add them in boot()).
        $this->app->singleton(RecordRulesRegistry::class);
        // What happens in the modules, and the messages people get about it.
        $this->app->singleton(Hook::class);
        $this->app->singleton(Messages::class);

        // Every log line of every channel: personal data masked, request id and user id added.
        $this->app->extend(ContextLogProcessor::class, fn ($processor) => new LogProcessor($processor));

        // The activity log as a report (needs the report module).
        $this->app->tag([ActivityReport::class], Report::TAG);
    }

    public function boot(): void
    {
        parent::boot();

        $this->activityLog();
        $this->logContext();

        // Lists every module's forms share; their choices are in master data.
        MasterList::define(PersonGender::LIST, 'Gender', PersonGender::OPTIONS);
        Phone::defineList();
        // The status of new tables and their metas.
        MasterList::define(EntityStatus::LIST, 'Status', EntityStatus::NAMES, locked: true);

        // public/ (admin screen scripts and styles), see Support\Assets.
        Assets::registerRoutes();

        // The device's time zone, set by the browser (not encrypted): see Support\LocalTime.
        if (method_exists(EncryptCookies::class, 'except')) {
            EncryptCookies::except([LocalTime::COOKIE, LocalTime::FORMAT_COOKIE]);
        }

        // 'laravel-assets' is re-published by the app after every `composer update`.
        $this->publishes([
            __DIR__.'/../public' => public_path('vendor/foundation'),
        ], ['laravel-assets', 'foundation-assets']);

        // GET /api: the module APIs and their versions (/api/{module}/{version}).
        // Built from the route list, so it also works with cached routes.
        if (! $this->app->routesAreCached()) {
            Route::middleware(['api', RequestMiddleware::class, ResponseMiddleware::class])->get('api', function () {
                $modules = [];

                foreach (Route::getRoutes()->getRoutes() as $route) {
                    if (preg_match('/^api\.(.+)\.(v[^.]+)\.status$/', (string) $route->getName(), $m)) {
                        $modules[$m[1]][] = $m[2];
                    }
                }

                return response()->json(['modules' => $modules]);
            })->name('api.index');
        }

        // Who made a row: 0, the system, when nobody is signed in (Support\Author).
        $author = fn (string $event, array $models) => Support\Author::fill($models[0]);
        Event::listen('eloquent.creating: *', $author);
        Event::listen('eloquent.updating: *', $author);

        // Run the admin check before route-model binding, so non-admins get
        // 403 rather than learning whether a record exists (404).
        $kernel = $this->app->make(HttpKernel::class);
        // First of all: a line written anywhere in the request carries its id.
        $kernel->prependMiddleware(AssignRequestId::class);
        $kernel->pushMiddleware(IgnoreListsInFilters::class);
        // Covers existing browser and Sanctum paths without duplicating domain
        // auth services. Guest callbacks and internal service calls have no user.
        $kernel->appendMiddlewareToGroup('web', EnsureActiveAccount::class);
        $kernel->appendMiddlewareToGroup('api', EnsureActiveAccount::class);
        // A hosts-only site (FoundationConf host_admins_only, off by default): web pages only.
        $kernel->appendMiddlewareToGroup('web', EnsureHostAccess::class);
        $kernel->addToMiddlewarePriorityAfter(
            AuthenticatesRequests::class,
            EnsureActiveAccount::class
        );
        if (method_exists($kernel, 'addToMiddlewarePriorityBefore')) {
            $kernel->addToMiddlewarePriorityBefore(SubstituteBindings::class, EnsureAdmin::class);
            // A module's attendee pages switched off (public.pages:{module}) go to the public site
            // before the sign-in check, so an old link opened while signed out lands there too.
            $kernel->addToMiddlewarePriorityBefore(AuthenticatesRequests::class, PublicPages::class);
        }

        // Old links with ULIDs (from before the move to UUIDv7, see Support\Uid) go to the new
        // address, on the routes of modules that have moved over; before the public-site and
        // sign-in redirects, so those already carry the new address.
        $kernel->appendMiddlewareToGroup('web', ConvertLegacyUids::class);
        $kernel->appendMiddlewareToGroup('api', ConvertLegacyUids::class);
        if (method_exists($kernel, 'addToMiddlewarePriorityBefore')) {
            $kernel->addToMiddlewarePriorityBefore(PublicPages::class, ConvertLegacyUids::class);
        }
        // Foundation's own records (entities, business entities, navigation), once its upgrade
        // migration has run. Not the business entity data API: its records live in other
        // modules' tables, which convert their own.
        foreach ([EntityController::class, BusinessEntityController::class, NavigationController::class, NavigationItemController::class] as $controller) {
            Uid::acceptLegacyFor($controller, '2026_12_09_000001_foundation_uids_to_uuid7');
        }
    }

    /** The request id and the person go along with a queued job (LogProcessor). */
    private function logContext(): void
    {
        Context::dehydrating(function ($context) {
            if ($userId = LogProcessor::userId()) {
                $context->add('user_id', $userId);
            }
        });
        // While a new version goes live jobs stay in the queue; the one running is finished.
        Queue::looping(fn () => Deploying::on() ? false : null);
        // A job no request started (the scheduler's) has an id of its own.
        Event::listen(JobProcessing::class, function (JobProcessing $event) {
            if (! Context::has('request_id')) {
                Context::add('request_id', 'job_'.($event->job->uuid() ?: Str::random(12)));
            }
        });
    }

    /** Foundation's own actions, what happens to entries when an account is deleted or merged, and their clean-up. */
    private function activityLog(): void
    {
        ActivityLog::actions('foundation', [
            'settings_changed' => 'Changed the settings of a module',
            'master_data_created' => 'Added a choice to master data',
            'master_data_changed' => 'Changed a choice in master data',
            'master_data_deleted' => 'Deleted a choice from master data',
            'menu_item_created' => 'Added a menu item',
            'menu_item_changed' => 'Changed a menu item',
            'menu_item_deleted' => 'Deleted a menu item',
            'business_entity_created' => 'Made a business entity',
            'business_entity_changed' => 'Changed a business entity',
            'business_entity_deleted' => 'Deleted a business entity',
            'person_exported' => 'Exported the data kept about a person',
            'record_created' => 'Created a record',
            'record_changed' => 'Changed a record',
            'record_deleted' => 'Deleted a record',
            'access_refused' => 'Was refused access',
        ]);

        AccountLifecycle::eraser('activity', function (int $userId): void {
            // The entries stay ("Deleted user" did it); where from is gone.
            ActivityMeta::query()->whereIn('meta_key', ActivityLog::DEVICE_KEYS)
                ->whereIn('ref_parent', Activity::query()->select('id')->where('user_id', $userId))->delete();
        });
        AccountLifecycle::mover('activity', function (int $from, int $to): array {
            Activity::query()->where('user_id', $from)->update(['user_id' => $to]);

            return [];
        });

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('activity:prune')->dailyAt('03:20')->withoutOverlapping();
            $schedule->command('logs:prune')->dailyAt('03:30')->withoutOverlapping();
        });
    }
}
