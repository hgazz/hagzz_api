<?php

namespace App\Providers;

use App\Services\TokenBlacklist;
use Illuminate\Support\ServiceProvider;
use Tymon\JWTAuth\Blacklist;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->extend('tymon.jwt.blacklist', fn (Blacklist $blacklist, $app) => (new TokenBlacklist($app['tymon.jwt.provider.storage']))
            ->setGracePeriod($blacklist->getGracePeriod())
            ->setRefreshTTL($blacklist->getRefreshTTL()));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
