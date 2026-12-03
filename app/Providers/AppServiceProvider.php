<?php

namespace App\Providers;

use App\Support\CompanyAccess;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('company.view', function ($user) {
            return CompanyAccess::atLeast($user, CompanyAccess::VIEWER);
        });

        Gate::define('company.operate', function ($user) {
            return CompanyAccess::atLeast($user, CompanyAccess::ACCOUNTANT);
        });

        Gate::define('company.admin', function ($user) {
            return CompanyAccess::atLeast($user, CompanyAccess::ADMIN);
        });

        Gate::define('super.admin', function ($user) {
            return (bool) $user->is_super_admin;
        });

        Blade::if('operate', fn () => Gate::allows('company.operate'));
        Blade::if('companyadmin', fn () => Gate::allows('company.admin'));
        Blade::if('superadmin', fn () => Gate::allows('super.admin'));
    }
}
