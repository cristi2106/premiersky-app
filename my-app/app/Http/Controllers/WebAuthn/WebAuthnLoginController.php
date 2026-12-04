<?php

namespace App\Http\Controllers\WebAuthn;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Laragear\WebAuthn\Http\Requests\AssertedRequest;
use Laragear\WebAuthn\Http\Requests\AssertionRequest;

/**
 * "Sign in with Face ID" -- passkey (WebAuthn) login.
 *
 * Passkeys are registered as discoverable credentials, so no email is needed:
 * the device itself offers the passkey(s) it holds for this domain.
 */
class WebAuthnLoginController extends Controller
{
    /**
     * Step 1: hand the device a fresh one-time challenge.
     */
    public function options(AssertionRequest $request): Responsable
    {
        // secureLogin(): Face ID / Touch ID / device passcode is *required*,
        // not just a tap -- the passkey is a full replacement for a password.
        return $request->secureLogin()->toVerify();
    }

    /**
     * Step 2: verify the signed challenge and start a session.
     */
    public function login(AssertedRequest $request): JsonResponse
    {
        // login() runs Auth::attempt() against the signed assertion and
        // regenerates the session id on success (same as password login).
        $user = $request->login(remember: true);

        if (! $user) {
            return response()->json([
                'message' => 'Face ID sign-in failed. Try again, or use your email and password.',
            ], 422);
        }

        return response()->json([
            'redirect' => redirect()->intended(route('dashboard', absolute: false))->getTargetUrl(),
        ]);
    }
}
