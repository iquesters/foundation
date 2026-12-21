<?php

namespace Iquesters\Foundation;

use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Iquesters\Foundation\Http\Controllers\BusinessEntityController;
use Iquesters\Foundation\Http\Controllers\EntityController;
use Iquesters\Foundation\Http\Controllers\NavigationController;
use Iquesters\Foundation\Http\Controllers\NavigationItemController;
use Iquesters\Foundation\Http\Middleware\ConvertLegacyUids;
use Iquesters\Foundation\Http\Middleware\EnsureActiveAccount;
use Iquesters\Foundation\Http\Middleware\EnsureAdmin;
use Iquesters\Foundation\Http\Middleware\EnsureHostAccess;
use Iquesters\Foundation\Http\Middleware\PublicPages;
use Iquesters\Foundation\Services\Entity\EntitySchemaResolver;
use Iquesters\Foundation\Support\Assets;
use Iquesters\Foundation\Support\BusinessEntity\BusinessEntityModels;
use Iquesters\Foundation\Support\BusinessEntity\Relations\RelationTypes;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\Uid;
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
    }

    public function boot(): void
    {
        parent::boot();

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
            Route::middleware('api')->get('api', function () {
                $modules = [];

                foreach (Route::getRoutes()->getRoutes() as $route) {
                    if (preg_match('/^api\.(.+)\.(v[^.]+)\.status$/', (string) $route->getName(), $m)) {
                        $modules[$m[1]][] = $m[2];
                    }
                }

                return response()->json(['success' => true, 'modules' => $modules]);
            })->name('api.index');
        }

        // Run the admin check before route-model binding, so non-admins get
        // 403 rather than learning whether a record exists (404).
        $kernel = $this->app->make(HttpKernel::class);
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
}
