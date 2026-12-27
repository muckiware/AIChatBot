/**
 * State of one dialogue turn built from the events of the stream (no DOM). Event forms:
 * token {t}, products {items: [{name, link, price, currency, …}]}, citations {items: [{title, url}]},
 * done {status, …}, error {code, message} (docs/stream-route.md).
 *
 * Links only come from "products" and "citations" and only with an http(s) URL. Data that is not
 * the expected JSON object is ignored, it never aborts the turn. After "done" or "error" the state
 * does not change any more.
 */

/**
 * @returns {{text: string, blocks: Array<object>, products: Array<object>, citations: Array<object>,
 *            finished: boolean, status: (string|null), error: ({code: string, message: string}|null)}}
 */
export function createTurnState() {
    return {
        text: '',
        blocks: [],
        products: [],
        citations: [],
        finished: false,
        status: null,
        error: null,
    };
}

/**
 * Applies one event of the stream to the state (in place) and returns the state.
 *
 * @param {object} state from createTurnState()
 * @param {{event: string, data: string}} event
 * @returns {object}
 */
export function applyEvent(state, event) {
    if (state.finished || event === null || typeof event !== 'object') {
        return state;
    }

    const data = parseEventData(event.data);
    const handler = HANDLERS[event.event];
    if (handler !== undefined) {
        handler(state, data);
    }

    return state;
}

/**
 * @param {unknown} raw data field of the event
 * @returns {object} the parsed object, {} for anything else (no array, no primitive, no broken JSON)
 */
export function parseEventData(raw) {
    if (typeof raw !== 'string') {
        return {};
    }
    try {
        const data = JSON.parse(raw);

        return isObject(data) ? data : {};
    } catch {
        return {};
    }
}

/**
 * @param {unknown} value
 * @returns {string|null} the URL when it starts with http (http: or https:), otherwise null
 */
export function safeHttpUrl(value) {
    return typeof value === 'string' && /^https?:\/\//i.test(value.trim()) ? value.trim() : null;
}

const HANDLERS = {
    token(state, data) {
        if (typeof data.t !== 'string' || data.t === '') {
            return;
        }
        state.text += data.t;
        const last = state.blocks[state.blocks.length - 1];
        if (last !== undefined && last.type === 'text') {
            last.text += data.t;
        } else {
            state.blocks.push({ type: 'text', text: data.t });
        }
    },

    products(state, data) {
        const items = listOf(data.items).map(toProduct).filter((item) => item !== null);
        if (items.length === 0) {
            return;
        }
        state.products.push(...items);
        state.blocks.push({ type: 'products', items });
    },

    citations(state, data) {
        const items = listOf(data.items).map(toCitation).filter((item) => item !== null);
        if (items.length === 0) {
            return;
        }
        state.citations.push(...items);
        state.blocks.push({ type: 'citations', items });
    },

    done(state, data) {
        state.finished = true;
        state.status = typeof data.status === 'string' && data.status !== '' ? data.status : 'ok';
    },

    error(state, data) {
        state.finished = true;
        state.error = {
            code: typeof data.code === 'string' ? data.code : '',
            message: typeof data.message === 'string' ? data.message : '',
        };
    },
};

function toProduct(item) {
    if (!isObject(item) || typeof item.name !== 'string' || item.name.trim() === '') {
        return null;
    }

    return {
        name: item.name,
        url: safeHttpUrl(item.link),
        price: typeof item.price === 'number' && Number.isFinite(item.price) ? item.price : null,
        currency: typeof item.currency === 'string' ? item.currency : '',
    };
}

function toCitation(item) {
    if (!isObject(item)) {
        return null;
    }
    const url = safeHttpUrl(item.url);
    if (url === null) {
        return null;
    }
    const title = typeof item.title === 'string' && item.title.trim() !== '' ? item.title.trim() : url;

    return { title, url };
}

function listOf(value) {
    return Array.isArray(value) ? value : [];
}

function isObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}
