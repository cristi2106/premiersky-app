/**
 * Public /sign/{token} page. Standalone entry — shares nothing with the
 * Inertia admin app. Visible text comes from the Blade view (lang/en/signing.php).
 */
import SignaturePad from 'signature_pad';
import { canSharePdf, prefetchPdf, sharePdf } from './utils/pdfShare';

// Show stored UTC timestamps in the viewer's own local time.
function localiseTimes() {
    const format = new Intl.DateTimeFormat(undefined, {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
        timeZoneName: 'short',
    });

    document.querySelectorAll('time.sg-local-time[datetime]').forEach((el) => {
        const date = new Date(el.getAttribute('datetime'));
        if (!Number.isNaN(date.getTime())) {
            el.title = el.textContent; // keep UTC on hover
            el.textContent = format.format(date);
        }
    });
}

function initSigning() {
    const form = document.getElementById('sign-form');
    const canvas = document.getElementById('signature-pad');
    if (!form || !canvas) return;

    const agree = document.getElementById('agree');
    const name = document.getElementById('signer_name');
    const clear = document.getElementById('signature-clear');
    const submit = document.getElementById('sign-submit');
    const hidden = document.getElementById('signature-input');

    const pad = new SignaturePad(canvas, {
        // Transparent background so the PNG sits cleanly on the PDF.
        backgroundColor: 'rgba(0,0,0,0)',
        penColor: '#0b1b3a',
        minWidth: 0.8,
        maxWidth: 2.6,
        throttle: 8,
    });

    // Size the backing store to the CSS box × devicePixelRatio so strokes are
    // crisp on retina phones, and keep the drawing across rotate/resize
    // (resizing a canvas wipes it, so redraw from the stroke data).
    let lastWidth = 0;
    const resize = () => {
        const rect = canvas.getBoundingClientRect();
        if (rect.width === 0 || Math.round(rect.width) === lastWidth) return; // iOS fires resize on scroll (URL bar)
        lastWidth = Math.round(rect.width);

        const ratio = Math.max(window.devicePixelRatio || 1, 1);
        const data = pad.toData();
        canvas.width = rect.width * ratio;
        canvas.height = rect.height * ratio;
        canvas.getContext('2d').scale(ratio, ratio);
        pad.clear();
        if (data.length) {
            pad.fromData(data);
        }
    };

    const update = () => {
        submit.disabled = !(agree.checked && name.value.trim().length >= 2 && !pad.isEmpty());
    };

    window.addEventListener('resize', resize);
    window.addEventListener('orientationchange', () => setTimeout(resize, 150));
    resize();

    pad.addEventListener('endStroke', update);
    agree.addEventListener('change', update);
    name.addEventListener('input', update);
    clear.addEventListener('click', () => {
        pad.clear();
        update();
    });

    let submitting = false;
    form.addEventListener('submit', (event) => {
        update();
        if (submit.disabled || submitting) {
            event.preventDefault();
            return;
        }
        submitting = true;
        hidden.value = exportTrimmed(pad, canvas);
        submit.disabled = true;
        submit.textContent = form.dataset.signingLabel || submit.textContent;
    });

    // Back/forward cache: re-enable if the page is restored after navigating away.
    window.addEventListener('pageshow', () => {
        submitting = false;
        update();
    });

    update();
}

/**
 * Export only the inked area (plus padding) at a sane size, so the stored
 * image isn't a mostly-empty full-width canvas.
 */
function exportTrimmed(pad, canvas) {
    const ctx = canvas.getContext('2d');
    const { width, height } = canvas;
    const pixels = ctx.getImageData(0, 0, width, height).data;
    let minX = width, minY = height, maxX = -1, maxY = -1;

    for (let y = 0; y < height; y++) {
        for (let x = 0; x < width; x++) {
            if (pixels[(y * width + x) * 4 + 3] > 0) {
                if (x < minX) minX = x;
                if (x > maxX) maxX = x;
                if (y < minY) minY = y;
                if (y > maxY) maxY = y;
            }
        }
    }

    if (maxX < 0) return pad.toDataURL('image/png');

    const pad_ = Math.round(Math.min(width, height) * 0.04);
    minX = Math.max(0, minX - pad_);
    minY = Math.max(0, minY - pad_);
    maxX = Math.min(width - 1, maxX + pad_);
    maxY = Math.min(height - 1, maxY + pad_);

    const w = maxX - minX + 1;
    const h = maxY - minY + 1;
    const scale = Math.min(1, 1200 / w, 600 / h);
    const out = document.createElement('canvas');
    out.width = Math.max(50, Math.round(w * scale));
    out.height = Math.max(20, Math.round(h * scale));
    out.getContext('2d').drawImage(canvas, minX, minY, w, h, 0, 0, Math.round(w * scale), Math.round(h * scale));

    return out.toDataURL('image/png');
}

// The Download button for the contract PDFs: share sheet, or a normal
// download where that isn't supported (see utils/pdfShare.js).
function initPdfButtons() {
    document.querySelectorAll('[data-pdf-share]').forEach((button) => {
        // An optional Share button (next to a plain download link) only
        // appears where the browser can share files; elsewhere it stays hidden.
        if (button.hasAttribute('data-share-optional')) {
            if (!canSharePdf()) return;
            button.hidden = false;
        }

        const url = button.dataset.pdfShare;
        const text = button.querySelector('[data-share-text]');
        const error = button.parentElement.querySelector('.sg-pdf-error');
        const labels = {
            idle: button.dataset.label,
            loading: button.dataset.labelLoading,
            'tap-again': button.dataset.labelTapAgain,
        };

        const setState = (state) => {
            button.dataset.shareState = state;
            text.textContent = labels[state] ?? labels.idle;
            button.setAttribute('aria-busy', state === 'loading' ? 'true' : 'false');
            if (error) {
                error.hidden = state !== 'failed';
                error.textContent = state === 'failed' ? button.dataset.labelFailed : '';
            }
        };

        button.addEventListener('touchstart', () => prefetchPdf(url).catch(() => {}), { passive: true });
        button.addEventListener('click', async () => {
            if (button.dataset.shareState === 'loading') return;
            setState('loading');
            const result = await sharePdf(url);
            // The link closed while the page was open: reload to show why.
            if (result === 'gone') {
                window.location.reload();
                return;
            }
            setState(result === 'tap-again' || result === 'failed' ? result : 'idle');
        });
    });
}

document.addEventListener('DOMContentLoaded', () => {
    localiseTimes();
    initSigning();
    initPdfButtons();
});
