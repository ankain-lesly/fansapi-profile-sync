<?php

declare(strict_types=1);

namespace App\Providers;

use App\Clients\LocalFixtureProfileSource;
use App\Clients\ProfileSource;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ProfileSource::class, LocalFixtureProfileSource::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
