<?php

use App\Http\Controllers\AircraftSpeedReferenceController;
use App\Http\Controllers\AircraftSpeedReferencePhotoController;
use App\Http\Controllers\AirportController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ContractController;
use App\Http\Controllers\ContractSignatureController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PublicSigningController;
use App\Http\Controllers\FlightCalculatorController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\QuoteController;
use App\Http\Controllers\QuoteOfferController;
use App\Http\Controllers\QuoteRequestController;
use App\Http\Controllers\TailController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::redirect('/', '/dashboard');

// Public e-signature pages — no login. Kept outside the auth group and
// isolated in PublicSigningController (see its doc comment). CSRF comes from
// the "web" group like every other form.
Route::prefix('sign/{token}')->name('signing.')->where(['token' => '[A-Za-z0-9]{1,128}'])->group(function () {
    Route::get('/', [PublicSigningController::class, 'show'])->middleware('throttle:signing-view')->name('show');
    Route::post('/', [PublicSigningController::class, 'sign'])->middleware('throttle:signing-submit')->name('sign');
    Route::get('contract.pdf', [PublicSigningController::class, 'pdf'])->middleware('throttle:signing-view')->name('pdf');
    Route::get('signed.pdf', [PublicSigningController::class, 'signedPdf'])->middleware('throttle:signing-view')->name('signed-pdf');
});

Route::middleware('auth')->group(function () {
    Route::get('/dashboard', function () {
        return Inertia::render('Dashboard');
    })->name('dashboard');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('/database', function () {
        return Inertia::render('Database/Index');
    })->name('database.index');

    Route::get('clients/search', [ClientController::class, 'search'])->name('clients.search');
    Route::resource('clients', ClientController::class)->except('show');

    Route::get('airports/search', [AirportController::class, 'search'])->name('airports.search');
    Route::resource('airports', AirportController::class)->except('show');

    Route::get('aircraft-speed-references/search', [AircraftSpeedReferenceController::class, 'search'])->name('aircraft-speed-references.search');
    Route::resource('aircraft-speed-references', AircraftSpeedReferenceController::class)->except('show');
    Route::post('aircraft-speed-references/{aircraft_speed_reference}/photo', [AircraftSpeedReferencePhotoController::class, 'store'])->name('aircraft-speed-references.photo.store');
    Route::delete('aircraft-speed-references/{aircraft_speed_reference}/photo/{slot}', [AircraftSpeedReferencePhotoController::class, 'destroy'])->name('aircraft-speed-references.photo.destroy')->whereIn('slot', [1, 2]);

    Route::get('flight-calculator', [FlightCalculatorController::class, 'index'])->name('flight-calculator.index');
    Route::post('flight-calculator/calculate', [FlightCalculatorController::class, 'calculate'])->name('flight-calculator.calculate');

    Route::get('contracts/{contract}/pdf', [ContractController::class, 'pdf'])->name('contracts.pdf');
    Route::post('contracts/{contract}/signature-requests', [ContractSignatureController::class, 'store'])->name('contracts.signature-requests.store');
    Route::delete('contracts/{contract}/signature-requests/active', [ContractSignatureController::class, 'destroy'])->name('contracts.signature-requests.cancel');
    Route::get('contracts/{contract}/signed-pdf', [ContractSignatureController::class, 'signedPdf'])->name('contracts.signed-pdf');
    Route::get('contracts/{contract}/signature-image', [ContractSignatureController::class, 'signatureImage'])->name('contracts.signature-image');

    Route::post('notifications/{id}/read', [NotificationController::class, 'read'])->name('notifications.read');
    Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::resource('contracts', ContractController::class)->except('show');

    Route::get('tails/search', [TailController::class, 'search'])->name('tails.search');
    Route::resource('tails', TailController::class)->except('show');

    Route::get('quotes', [QuoteController::class, 'index'])->name('quotes.index');
    Route::post('quote-requests/{quoteRequest}/offers', [QuoteOfferController::class, 'store'])->name('quote-requests.offers.store');
    Route::patch('quote-offers/{quoteOffer}', [QuoteOfferController::class, 'update'])->name('quote-offers.update');
    Route::get('quote-offers/{quoteOffer}/photo-options', [QuoteOfferController::class, 'photoOptions'])->name('quote-offers.photo-options');
    Route::post('quote-offers/{quoteOffer}/generate-contract', [QuoteOfferController::class, 'generateContract'])->name('quote-offers.generate-contract');
    Route::post('quote-requests', [QuoteRequestController::class, 'store'])->name('quote-requests.store');
    Route::get('quote-requests/{quoteRequest}/schedule', [QuoteRequestController::class, 'editSchedule'])->name('quote-requests.schedule.edit');
    Route::put('quote-requests/{quoteRequest}/schedule', [QuoteRequestController::class, 'updateSchedule'])->name('quote-requests.schedule.update');
    Route::delete('quotes/history', [QuoteRequestController::class, 'clearHistory'])->name('quote-requests.clear-history');
    Route::patch('quote-requests/{quoteRequest}', [QuoteRequestController::class, 'update'])->name('quote-requests.update');
    Route::delete('quote-requests/{quoteRequest}', [QuoteRequestController::class, 'destroy'])->name('quote-requests.destroy');
    Route::get('quote-requests/{quoteRequest}/pdf', [QuoteRequestController::class, 'pdf'])->name('quote-requests.pdf');
});

require __DIR__.'/auth.php';
