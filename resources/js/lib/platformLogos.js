/**
 * Which platform marks we ship, and how to find one for a given answer.
 *
 * The files in public/images/social are the official brand marks (simple-icons,
 * brand colours applied), so adding a platform is dropping an SVG in there and
 * adding one line here - no inline paths to hand-maintain, which is how the old
 * review-source glyphs ended up being a text character with a hand-drawn arrow.
 *
 * `logoIdFor` exists because the same platform arrives under several spellings:
 * a static option is `instagram`, a detected profile is `@brand · Instagram`,
 * and an ad platform is `meta`. Matching on the whole string keeps every one of
 * those rendering the same mark.
 */

/** id → file under public/images/social. */
export const PLATFORM_LOGOS = {
    instagram: 'instagram.svg',
    tiktok: 'tiktok.svg',
    facebook: 'facebook.svg',
    youtube: 'youtube.svg',
    pinterest: 'pinterest.svg',
    linkedin: 'linkedin.svg',
    snapchat: 'snapchat.svg',
    reddit: 'reddit.svg',
    whatsapp: 'whatsapp.svg',
    x: 'x.svg',
    google: 'google.svg',
    meta: 'meta.svg',
    openai: 'openai.svg',
    trustpilot: 'trustpilot.svg',
    amazon: 'amazon.svg',
    apple: 'apple.svg',
};

/**
 * Aliases → canonical id. Longest keys are tried first (see logoIdFor), so
 * "google ads" resolves before the bare "google" inside it.
 */
const ALIASES = {
    'x (twitter)': 'x',
    twitter: 'x',
    'google ads': 'google',
    'google search': 'google',
    'app store': 'apple',
    appstore: 'apple',
    ios: 'apple',
    chatgpt: 'openai',
    claude: 'openai',
    'facebook / instagram': 'meta',
};

const LOOKUP = { ...Object.fromEntries(Object.keys(PLATFORM_LOGOS).map((k) => [k, k])), ...ALIASES };
const KEYS_BY_LENGTH = Object.keys(LOOKUP).sort((a, b) => b.length - a.length);

/**
 * The platform mark for a free-form value/label, or null when it names no
 * platform we ship. Matched on word boundaries so "next" never resolves to "x".
 *
 * @param {string | null | undefined} text
 * @returns {string | null}
 */
export function logoIdFor(text) {
    if (typeof text !== 'string' || text.trim() === '') return null;
    const haystack = text.toLowerCase();

    for (const key of KEYS_BY_LENGTH) {
        if (new RegExp(`(^|[^a-z0-9])${key.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}([^a-z0-9]|$)`).test(haystack)) {
            return LOOKUP[key];
        }
    }

    return null;
}

/** Public path for a platform id, or null when we ship no mark for it. */
export function platformLogoSrc(id) {
    const file = PLATFORM_LOGOS[id ?? ''];

    return file ? `/images/social/${file}` : null;
}
