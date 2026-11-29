<?php

namespace App\Providers;

use App\Amazon\Ingestion\AmazonFetcher;
use App\Amazon\Ingestion\Fetcher;
use App\Mail\Transport\GmailApiTransport;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Phase 1 ingestion reaches Amazon only through the read-only fetcher; tests bind a fake.
        $this->app->bind(Fetcher::class, AmazonFetcher::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Mail::extend('gmail_api', fn () => new GmailApiTransport);

        // Admins are superusers: every permission check (tool access
        // included) short-circuits to true for them, so they see/can use
        // every tool without needing the per-tool checkbox too.
        Gate::before(fn ($user) => $user->hasRole('admin') ? true : null);
    }
}
