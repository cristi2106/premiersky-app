<?php

namespace App\Providers;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Laragear\WebAuthn\Events\CredentialAsserted;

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
        Vite::prefetch(concurrency: 3);

        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        // Apple passkeys always report a signature counter of 0, so a
        // successful Face ID login leaves the credential row unchanged.
        // Touch it so updated_at doubles as "last used" in the device list.
        Event::listen(CredentialAsserted::class, function (CredentialAsserted $event) {
            $event->credential->touch();
        });
    }
}
