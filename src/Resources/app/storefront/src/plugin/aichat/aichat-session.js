/**
 * Session id of the chat per browser tab (no DOM): crypto.randomUUID(), kept in sessionStorage under
 * "aichat-session". Without randomUUID a version 4 UUID is built from getRandomValues (or, as a last
 * resort, Math.random), so the route always gets the same pattern.
 */

export const SESSION_STORAGE_KEY = 'aichat-session';

const UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

/**
 * @param {unknown} value
 * @returns {boolean}
 */
export function isSessionId(value) {
    return typeof value === 'string' && UUID_PATTERN.test(value);
}

/**
 * @param {Crypto|undefined} cryptoApi usually window.crypto
 * @returns {string} UUID with hyphens
 */
export function createSessionId(cryptoApi) {
    if (cryptoApi && typeof cryptoApi.randomUUID === 'function') {
        return cryptoApi.randomUUID();
    }

    const bytes = new Uint8Array(16);
    if (cryptoApi && typeof cryptoApi.getRandomValues === 'function') {
        cryptoApi.getRandomValues(bytes);
    } else {
        for (let i = 0; i < bytes.length; i += 1) {
            bytes[i] = Math.floor(Math.random() * 256);
        }
    }
    bytes[6] = (bytes[6] & 0x0f) | 0x40; // version 4
    bytes[8] = (bytes[8] & 0x3f) | 0x80; // variant 10xx

    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');

    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

/**
 * The id stored for this tab, or a new one that is stored. A blocked storage gives a new id.
 *
 * @param {Storage|null|undefined} storage usually window.sessionStorage
 * @param {Crypto|undefined} cryptoApi usually window.crypto
 * @returns {string}
 */
export function sessionIdFrom(storage, cryptoApi) {
    try {
        const stored = storage ? storage.getItem(SESSION_STORAGE_KEY) : null;
        if (isSessionId(stored)) {
            return stored;
        }
    } catch {
        // Storage not available (privacy mode, blocked): fall through to a new id.
    }

    const id = createSessionId(cryptoApi);
    try {
        if (storage) {
            storage.setItem(SESSION_STORAGE_KEY, id);
        }
    } catch {
        // The id then lasts as long as the page.
    }

    return id;
}
