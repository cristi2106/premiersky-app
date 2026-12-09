// The Quotes list page the user was last on (page, search and filters),
// so a quote's "All quotes" link returns there rather than to page 1.
// Per browser tab (sessionStorage), like the browser's own Back.
const KEY = 'premiersky.quotes.listUrl';

export function rememberQuoteListUrl(url) {
    try {
        sessionStorage.setItem(KEY, url);
    } catch {
        // Private mode / storage disabled: the link just goes to page 1.
    }
}

export function quoteListUrl(fallback) {
    try {
        const url = sessionStorage.getItem(KEY);

        // Only ever a same-site path we stored ourselves.
        return url && url.startsWith('/quotes') ? url : fallback;
    } catch {
        return fallback;
    }
}
