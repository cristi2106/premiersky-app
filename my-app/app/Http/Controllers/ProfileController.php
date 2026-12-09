<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): Response
    {
        $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);

        return Inertia::render('Profile/Edit', [
            'status' => session('status'),
            'passkeys' => $request->user()->webAuthnCredentials()
                ->whereEnabled()
                ->latest()
                ->get()
                ->map(fn ($credential) => [
                    'id' => $credential->id,
                    'alias' => $credential->alias ?: 'Unnamed device',
                    'created_at' => $credential->created_at?->toIso8601String(),
                    'last_used_at' => $credential->updated_at?->toIso8601String(),
                ])
                ->values(),
            // Lets the "Add this device" form skip the password field while a
            // recent confirmation is still valid.
            'passwordRecentlyConfirmed' => time() - $confirmedAt < (int) config('auth.password_timeout', 10800),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());
        $request->user()->save();

        return Redirect::route('profile.edit');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
