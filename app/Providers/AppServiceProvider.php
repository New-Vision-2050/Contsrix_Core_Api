<?php

namespace App\Providers;

use App\Channels\SmsChannel;
use App\Channels\VoiceChannel;
use App\Channels\WhatsAppChannel;
use App\Http\Controllers\HelperClass\MailClass;
use Illuminate\Support\Facades\Notification;
use App\Support\Permission\CachedPermissionRegistrar;
use App\Support\TenantLookupCache;
use Illuminate\Support\ServiceProvider;
use Modules\Company\CompanyCore\Models\Domain;
use Modules\RoleAndPermission\Providers\RoleAndPermissionServiceProvider;
use Modules\WebsiteCMS\WebsiteTheme\Models\WebsiteTheme;
use Spatie\Permission\PermissionRegistrar;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {

        if (!$this->app->environment('production') && class_exists(\Laravel\Telescope\TelescopeServiceProvider::class)) {
            $this->app->register(\Laravel\Telescope\TelescopeServiceProvider::class);
            $this->app->register(TelescopeServiceProvider::class);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Spatie binds its registrar in its own boot(), which runs before this provider.
        $this->app->singleton(PermissionRegistrar::class, CachedPermissionRegistrar::class);

        // Spatie's boot() also defines `->permission()` on routes, with one argument only. Replace it here, before any
        // module boots and loads its routes, so that a list of permissions on a route is honoured everywhere.
        RoleAndPermissionServiceProvider::registerRouteMacros();

        $this->registerTenantLookupInvalidation();

        Notification::extend('sms', function ($app) {
            return new SmsChannel();
        });

        Notification::extend('whatsapp', function ($app) {
            return new WhatsAppChannel();
        });

        Notification::extend('voice', function ($app) {
            return new VoiceChannel();
        });

        // Defer mail config loading to avoid database query during bootstrap
        // This will only run when mail is actually needed
        $this->app->resolving('mailer', function () {
            try {
                (new MailClass())->setConfig();
            } catch (\Exception $e) {
                //skip if there is an error and we will use config from env file
            }
        });
    }

    /**
     * X-Domain -> company id is cached (see DomainToTenantMiddleware). Forget the old and the
     * new address whenever one is created, changed, restored or deleted.
     */
    private function registerTenantLookupInvalidation(): void
    {
        $forget = function (string $column) {
            return function ($model) use ($column) {
                TenantLookupCache::forgetDomain($model->getOriginal($column));
                TenantLookupCache::forgetDomain($model->getAttribute($column));
            };
        };

        Domain::saved($forget('domain'));
        Domain::deleted($forget('domain'));
        WebsiteTheme::saved($forget('url'));
        WebsiteTheme::deleted($forget('url'));
    }
}
