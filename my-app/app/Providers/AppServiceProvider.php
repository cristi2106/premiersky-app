<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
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
        // Public /sign/{token} pages: generous enough for a client re-opening
        // the link and downloading the PDF, tight on submits (keyed per IP and
        // per link so one link can't be hammered from many tabs).
        $tooMany = fn () => response()
            ->view('signing.state', ['state' => 'too_many', 'token' => null], 429)
            ->header('X-Robots-Tag', 'noindex, nofollow');

        RateLimiter::for('signing-view', fn (Request $request) => Limit::perMinute(30)
            ->by('signing-view|'.$request->ip())
            ->response($tooMany));

        RateLimiter::for('signing-submit', fn (Request $request) => Limit::perMinute(5)
            ->by('signing-submit|'.$request->ip().'|'.hash('sha256', (string) $request->route('token')))
            ->response($tooMany));

        Event::listen(CredentialAsserted::class, function (CredentialAsserted $event) {
            $event->credential->touch();
        });
    }
}
