/**
 * Download / share helpers for every PDF button: the admin app (Vue) and the
 * public signing page (signing.js) both use them.
 *
 * Why this exists: in the iOS home-screen app (standalone PWA), a PDF opened
 * in place has no share button, no download and no way back. So every PDF
 * has a single "Download" button that fetches the PDF and hands the file to
 * the Web Share API, which opens the iPhone share sheet (WhatsApp, Mail,
 * Save to Files, AirDrop). Where files can't be shared it falls back to a
 * normal download: the server answers with Content-Disposition: attachment
 * (see App\Support\PdfResponse), and inside the home-screen app it opens in
 * a new window, which iOS shows as a Safari sheet with Share and Done.
 */

/** True inside the installed home-screen app. */
export function isStandalone() {
    return window.matchMedia?.('(display-mode: standalone)').matches || window.navigator.standalone === true;
}

/** Target for a "Download" link: a new window only inside the home-screen app. */
export function downloadTarget() {
    return isStandalone() ? '_blank' : undefined;
}

/** Same URL with ?view=1: the server then sends the PDF inline, for previews. */
export function previewUrl(url) {
    const u = new URL(url, window.location.href);
    u.searchParams.set('view', '1');
    return u.toString();
}

let shareSupport;

/** Whether this browser can share a PDF file (iOS 15+, Android Chrome, Safari, Edge…). */
export function canSharePdf() {
    if (shareSupport !== undefined) return shareSupport;

    try {
        const probe = new File([new Blob(['%PDF'], { type: 'application/pdf' })], 'probe.pdf', { type: 'application/pdf' });
        shareSupport = typeof navigator.share === 'function' && typeof navigator.canShare === 'function' && navigator.canShare({ files: [probe] });
    } catch {
        shareSupport = false;
    }

    return shareSupport;
}

// url -> Promise<File> while loading; url -> { file, at } once loaded. A
// loaded file lets the next tap call navigator.share() straight away, which
// iOS needs. Kept briefly and dropped after use, so an edited quote or
// contract is never shared from an old copy.
const pending = new Map();
const loaded = new Map();
const FRESH_MS = 60_000;

function freshFile(url) {
    const entry = loaded.get(url);
    if (!entry) return null;
    if (Date.now() - entry.at > FRESH_MS) {
        loaded.delete(url);
        return null;
    }

    return entry.file;
}

function filenameFrom(response, fallback) {
    const header = response.headers.get('Content-Disposition') || '';
    const star = header.match(/filename\*=UTF-8''([^;]+)/i);
    if (star) {
        try {
            return decodeURIComponent(star[1]);
        } catch {
            /* fall through */
        }
    }
    const plain = header.match(/filename="?([^";]+)"?/i);

    return plain ? plain[1] : fallback;
}

/** Start fetching the PDF early (e.g. on touchstart) so the tap shares faster. */
export function prefetchPdf(url, fallbackName = 'Premier-Sky.pdf') {
    const fresh = freshFile(url);
    if (fresh) return Promise.resolve(fresh);
    if (pending.has(url)) return pending.get(url);

    const promise = fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/pdf' } })
        .then(async (response) => {
            const type = response.headers.get('Content-Type') || '';
            if (!response.ok || !type.includes('application/pdf')) {
                const error = new Error(`PDF request failed (${response.status})`);
                error.status = response.status;
                throw error;
            }
            const blob = await response.blob();
            const file = new File([blob], filenameFrom(response, fallbackName), { type: 'application/pdf' });
            loaded.set(url, { file, at: Date.now() });

            return file;
        })
        .finally(() => pending.delete(url));

    pending.set(url, promise);

    return promise;
}

/** A normal download of the attachment response. */
export function downloadPdf(url) {
    const a = document.createElement('a');
    a.href = url;
    a.rel = 'noopener';
    // In the home-screen app a new window (iOS: Safari sheet with Share and
    // Done) works better than the download attribute.
    const target = downloadTarget();
    if (target) a.target = target;
    else a.download = '';
    document.body.appendChild(a);
    a.click();
    a.remove();
}

/**
 * Share the PDF at `url`. Resolves to one of:
 *   'shared'     the share sheet was used
 *   'cancelled'  the user closed the share sheet
 *   'tap-again'  the file is ready but iOS wants a fresh tap to open the
 *                share sheet (the download took too long after the first tap)
 *   'downloaded' sharing isn't available, so it downloaded instead
 *   'gone'       the server says the PDF is no longer available (410), e.g.
 *                the client's signing link closed after signing
 *   'failed'     the PDF couldn't be loaded
 */
export async function sharePdf(url, fallbackName) {
    if (!canSharePdf()) {
        downloadPdf(url);
        return 'downloaded';
    }

    // Already loaded: call share() synchronously, still inside the tap.
    const ready = freshFile(url);
    if (ready) return runShare(ready, url);

    let file;
    try {
        file = await prefetchPdf(url, fallbackName);
    } catch (error) {
        return error?.status === 410 ? 'gone' : 'failed';
    }

    return runShare(file, url);
}

async function runShare(file, url) {
    try {
        // Files only: adding text or a URL makes some apps (WhatsApp) drop the file.
        await navigator.share({ files: [file] });
        loaded.delete(url);
        return 'shared';
    } catch (error) {
        // Keep the file for the next tap; it's what makes that tap work.
        if (error?.name === 'NotAllowedError') return 'tap-again';
        loaded.delete(url);
        if (error?.name === 'AbortError') return 'cancelled';
        downloadPdf(url);
        return 'downloaded';
    }
}
