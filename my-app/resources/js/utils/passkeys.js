// Passkeys (Face ID / Touch ID) via @laragear/webpass, which pairs with the
// laragear/webauthn package on the server. One shared instance so every call
// sends Laravel's XSRF cookie as a header (CSRF stays ON for these routes).
import Webpass from '@laragear/webpass/dist/webpass.mjs';

const webpass = Webpass.create({
    findXsrfToken: true,
    credentials: 'same-origin',
});

export function passkeysSupported() {
    return typeof window !== 'undefined' && Webpass.isSupported();
}

// Best-effort device label for the "Add this device" name field.
export function guessDeviceName() {
    const ua = navigator.userAgent || '';
    if (/iPhone/.test(ua)) return 'iPhone';
    if (/iPad/.test(ua)) return 'iPad';
    // iPadOS reports itself as a Mac; touch support gives it away.
    if (/Macintosh/.test(ua)) return navigator.maxTouchPoints > 1 ? 'iPad' : 'Mac';
    if (/Android/.test(ua)) return 'Android phone';
    if (/Windows/.test(ua)) return 'Windows PC';
    return 'This device';
}

// Turns a webpass/ofetch error into one short sentence for the user.
// Returns null when the user simply cancelled the Face ID sheet.
export function describePasskeyError(error, fallback) {
    if (!error) return null;

    // Browser-side failures arrive wrapped as "...Cancelled" with the real
    // DOMException name in `cause` -- check the specific causes first.
    const name = error.name || '';
    const cause = error.cause?.name || '';
    if (cause === 'InvalidStateError') {
        return 'This device already has a passkey for this account.';
    }
    if (cause === 'SecurityError') {
        return 'Passkeys are not set up for this web address. Check WEBAUTHN_ID in .env.';
    }
    if (
        cause === 'NotAllowedError' ||
        cause === 'AbortError' ||
        name === 'AssertionCancelled' ||
        name === 'AttestationCancelled'
    ) {
        return null; // user dismissed the Face ID sheet
    }

    const status = error.statusCode ?? error.status ?? error.response?.status;
    if (status === 429) return 'Too many attempts. Wait a minute and try again.';
    if (status === 419) return 'Your session expired. Reload the page and try again.';
    if (status === 423) return 'Please confirm your password first.';

    const data = error.data ?? error.response?._data;
    const firstError = data?.errors && Object.values(data.errors)[0]?.[0];

    return firstError || data?.message || fallback;
}

export function signInWithPasskey() {
    return webpass.assert(
        { path: route('webauthn.login.options') },
        { path: route('webauthn.login') },
    );
}

export function registerPasskey(alias) {
    return webpass.attest(
        { path: route('passkeys.options') },
        { path: route('passkeys.store'), body: { alias } },
    );
}
