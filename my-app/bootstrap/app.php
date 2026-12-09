<?php

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Codespaces (and any HTTPS-terminating load balancer) reaches this
        // container over plain HTTP with Host: localhost:8000, but sends the
        // real public origin in X-Forwarded-Host/-Proto/-Port. Trusting those
        // is what lets url()/route()/redirect() build absolute URLs that point
        // back at the origin the browser actually used. Without it Laravel
        // builds every redirect from the internal host, which sends the
        // browser to a *different* origin than the one holding its session
        // cookie. The proxy is the only route into this container, so there is
        // no untrusted path that could spoof these headers.
        $middleware->trustProxies(at: '*');

        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The passkey endpoints are called with fetch/axios, not Inertia: they
        // need real JSON errors (401/422/429). A redirect there would be
        // followed silently and look like success -- e.g. a wrong password at
        // "confirm password" would appear accepted.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*')
                || ($request->expectsJson() && $request->is('webauthn/*', 'profile/passkeys/*')),
        );

        // 419 = the form's CSRF token no longer matches the session (typically
        // a home-screen PWA left open past SESSION_LIFETIME). Instead of an
        // error modal -- which made a *correct* password look rejected on the
        // first try -- send the user back to a freshly rendered page, which
        // carries a new token, with a plain explanation.
        $exceptions->respond(function ($response, Throwable $e, Request $request) {
            // fetch/axios callers (passkeys) get the plain 419 and explain it.
            if ($response->getStatusCode() !== 419 || $request->is('api/*') || $request->expectsJson()) {
                return $response;
            }

            if ($request->is('login')) {
                return redirect()->route('login')
                    ->with('status', 'Your session expired. Please sign in again.');
            }

            return back()->with('error', 'Your session expired. Please try again.');
        });
    })->create();
