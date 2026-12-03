<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Flip signing links past their expiry to "expired" so the Contracts list
// stays accurate even if nobody opens them (they are also expired lazily).
Schedule::call(fn () => app(\App\Services\ContractSigningService::class)->expireStale())
    ->hourly()
    ->name('expire-signing-links')
    ->withoutOverlapping();
