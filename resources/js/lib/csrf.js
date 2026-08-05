// CSRF headers for raw `fetch()` calls.
//
// Why this exists instead of reading `<meta name="csrf-token">` directly: that
// tag is rendered ONCE into the Blade document, so it goes stale the moment the
// session's token rotates while the SPA stays mounted. Impersonation is exactly
// that case. lab404's quietLogin() runs SessionGuard::updateSession(), which
// calls session()->regenerate(true) and mints a brand new `_token`, and both the
// take and leave visits are Inertia XHRs that never reload the document. Every
// raw fetch that sent the meta token then failed with 419 "CSRF token mismatch"
// until the user refreshed the page.
//
// Inertia's own router calls were unaffected because axios reads the XSRF-TOKEN
// cookie, which Laravel re-sets on every response and is therefore always
// current. This helper does the same thing for hand-rolled fetches.
//
// The cookie carries the ENCRYPTED token (EncryptCookies does not exempt it),
// which is why it must go back in `X-XSRF-TOKEN` (the header the server
// decrypts) and never in `X-CSRF-TOKEN`.

/**
 * Exactly ONE CSRF header, ready to spread into a fetch's `headers`.
 *
 * Never both: Laravel's getTokenFromRequest() reads `X-CSRF-TOKEN` first and
 * only falls back to `X-XSRF-TOKEN` when it is absent, so sending both would let
 * a stale meta token win and reintroduce the bug this helper exists to kill.
 *
 * @returns {Record<string, string>}
 */
export function csrfHeaders() {
    const cookie = readCookie('XSRF-TOKEN');
    if (cookie) return { 'X-XSRF-TOKEN': cookie };

    // No cookie yet (first response of a brand new session): the document's meta
    // token is current by definition, so it is the correct fallback.
    const meta = typeof document !== 'undefined'
        ? document.querySelector('meta[name="csrf-token"]')?.content
        : null;

    return meta ? { 'X-CSRF-TOKEN': meta } : {};
}

/**
 * One cookie by exact name, url-decoded. Null when absent or off-browser.
 *
 * @param {string} name
 * @returns {string|null}
 */
export function readCookie(name) {
    if (typeof document === 'undefined') return null;

    // Anchored on `^` or `; ` so `XSRF-TOKEN` cannot be satisfied by a cookie
    // named `OTHER-XSRF-TOKEN`.
    const escaped = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const match = document.cookie.match(new RegExp(`(?:^|;\\s*)${escaped}=([^;]*)`));

    return match ? decodeURIComponent(match[1]) : null;
}
