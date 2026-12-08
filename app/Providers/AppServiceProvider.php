<?php

namespace App\Providers;

use App\Support\Progress\ProgressRecorder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ProgressRecorder::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Filling progress of the versions: recorded when a request saved counted data (no scheduled task).
        DB::listen(fn (QueryExecuted $query) => $this->app->make(ProgressRecorder::class)->notice($query));
        $this->app->terminating(fn () => $this->app->make(ProgressRecorder::class)->flush());
    }
}
