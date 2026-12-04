<?php

namespace App\Http\Controllers\WebAuthn;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragear\WebAuthn\Http\Requests\AttestationRequest;
use Laragear\WebAuthn\Http\Requests\AttestedRequest;

/**
 * Profile > "Face ID & passkeys": add, list and remove this user's passkeys.
 */
class PasskeyController extends Controller
{
    /**
     * Confirm the account password before a device may be added. Sets the
     * same session flag as Laravel's password.confirm screen, so the
     * confirmation is valid for config('auth.password_timeout') (3 h).
     */
    public function confirmPassword(Request $request): JsonResponse
    {
        $request->validate([
            'password' => ['required', 'string', 'current_password:web'],
        ]);

        $request->session()->passwordConfirmed();

        return response()->json(['confirmed' => true]);
    }

    /**
     * Step 1 of adding a device: creation options for the authenticator.
     * Route is behind 'password.confirm' (423 JSON if not confirmed).
     */
    public function options(AttestationRequest $request): Responsable
    {
        return $request
            ->secureRegistration() // Face ID / Touch ID required
            ->userless()           // discoverable: one-tap login, no email
            ->toCreate();
    }

    /**
     * Step 2: verify the new public key and store it with its device name.
     */
    public function store(AttestedRequest $request): JsonResponse
    {
        $alias = $request->validate([
            'alias' => ['required', 'string', 'max:60'],
        ])['alias'];

        $id = $request->save(['alias' => trim($alias)]);

        return response()->json(['id' => $id], 201);
    }

    /**
     * Remove one of the signed-in user's own passkeys.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $data = $request->validate(['id' => ['required', 'string']]);

        $deleted = $request->user()->webAuthnCredentials()
            ->whereKey($data['id'])
            ->delete();

        return back()->with(
            $deleted ? 'success' : 'error',
            $deleted ? 'Passkey removed.' : 'Passkey not found.'
        );
    }
}
