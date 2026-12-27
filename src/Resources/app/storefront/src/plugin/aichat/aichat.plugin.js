/**
 * AI chat widget of the storefront (Task 5.3).
 *
 * Mounted on the footer container [data-aichat] (layout/aichat/aichat.html.twig), options from
 * data-aichat-options: endpoint, accessKey, consentRequired, labels. Sends a question to
 * POST /store-api/ai-chat and reads the event stream (token, products, citations, done, error).
 * Texts are set with textContent and elements built with DOM methods; links only come from the
 * "products" and "citations" events and only with an http(s) URL.
 */
import Plugin from 'src/plugin-system/plugin.class';
import CookieStorage from 'src/helper/storage/cookie-storage.helper';

import TEMPLATE from './aichat.plugin.html';
import { readEventStream } from './aichat-event-stream';
import { sessionIdFrom } from './aichat-session';
import { formatPrice, parseAnswerText } from './aichat-text-format';
import { applyEvent, createTurnState, safeHttpUrl } from './aichat-turn-state';

const COOKIE_NAME = 'aichat';
// Event of the CookieConfiguration plugin (6.6 and 6.7); the suffix lets destroy() remove only our listener.
const COOKIE_UPDATE_EVENT = 'CookieConfiguration_Update.Aichat';
const HISTORY_KEY = 'aichat-history';
const MAX_HISTORY = 40;
const MAX_LENGTH = 2000;

/** Notices for "done" with a status other than "ok" (label keys). */
const STATUS_LABELS = {
    time_limit: 'statusTimeLimit',
    step_limit: 'statusStepLimit',
    no_results: 'statusNoResults',
};

export default class AichatPlugin extends Plugin {
    static options = {
        endpoint: '',
        accessKey: '',
        consentRequired: false,
        labels: {},
    };

    init() {
        if (typeof this.options.endpoint !== 'string' || this.options.endpoint === ''
            || typeof this.options.accessKey !== 'string' || this.options.accessKey === '') {
            return;
        }

        this._controller = null;
        this._busy = false;
        this._history = [];
        this._render();
        this._registerEvents();
        this._restoreHistory();
        this._updateCounter();
        this._updateConsentView();
    }

    destroy() {
        this._abort();
        if (this._onCookieUpdate && document.$emitter) {
            document.$emitter.unsubscribe(COOKIE_UPDATE_EVENT);
        }
        if (this._refs) {
            this.el.replaceChildren(); // a new instance renders its own window
            this.el.classList.remove('aichat--open');
        }
    }

    // --- Setup ----------------------------------------------------------------------------------

    _render() {
        const template = document.createElement('template');
        template.innerHTML = TEMPLATE; // static markup of the plugin, no data
        this.el.classList.add('aichat');
        this.el.appendChild(template.content);

        this._refs = {};
        this.el.querySelectorAll('[data-aichat-ref]').forEach((node) => {
            this._refs[node.dataset.aichatRef] = node;
        });
        this.el.querySelectorAll('[data-aichat-label]').forEach((node) => {
            node.textContent = this._label(node.dataset.aichatLabel);
        });
        this._refs.input.setAttribute('placeholder', this._label('inputPlaceholder'));
    }

    _registerEvents() {
        const { toggle, close, consentButton, form, input } = this._refs;

        toggle.addEventListener('click', () => (this._isOpen() ? this._close() : this._open()));
        close.addEventListener('click', () => this._close());
        consentButton.addEventListener('click', () => this._openCookieSettings());
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            this._submit();
        });
        input.addEventListener('keydown', (event) => this._onInputKeydown(event));
        input.addEventListener('input', () => this._updateCounter());
        this._refs.window.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                this._close();
            }
        });

        this._onCookieUpdate = () => this._updateConsentView();
        if (document.$emitter) {
            document.$emitter.subscribe(COOKIE_UPDATE_EVENT, this._onCookieUpdate);
        }
    }

    // --- Window and consent ---------------------------------------------------------------------

    _isOpen() {
        return !this._refs.window.hidden;
    }

    _open() {
        this._refs.window.hidden = false;
        this._refs.toggle.setAttribute('aria-expanded', 'true');
        this.el.classList.add('aichat--open');
        this._updateConsentView();
        this._scrollToEnd();
        const target = this._hasConsent() ? this._refs.input : this._refs.consentButton;
        target.focus();
    }

    _close() {
        this._abort();
        this._refs.window.hidden = true;
        this._refs.toggle.setAttribute('aria-expanded', 'false');
        this.el.classList.remove('aichat--open');
        this._refs.toggle.focus();
    }

    /** Without required consent always true; otherwise the cookie "aichat" set by the cookie configuration. */
    _hasConsent() {
        if (this.options.consentRequired !== true) {
            return true;
        }
        const value = CookieStorage.getItem(COOKIE_NAME);

        return typeof value === 'string' && value !== '';
    }

    _updateConsentView() {
        const consent = this._hasConsent();
        if (!consent) {
            this._abort();
        }
        this._refs.consent.hidden = consent;
        this._refs.chat.hidden = !consent;
    }

    /** Opens the cookie settings of the storefront (off-canvas of the CookieConfiguration plugin). */
    _openCookieSettings() {
        const instances = window.PluginManager ? window.PluginManager.getPluginInstances('CookieConfiguration') : [];
        const configuration = instances && instances.length > 0 ? instances[0] : null;
        if (configuration && typeof configuration.openOffCanvas === 'function') {
            configuration.openOffCanvas();
        }
    }

    // --- Input ----------------------------------------------------------------------------------

    _onInputKeydown(event) {
        if (event.key !== 'Enter' || event.shiftKey || event.isComposing) {
            return;
        }
        event.preventDefault();
        this._submit();
    }

    _updateCounter() {
        const length = this._refs.input.value.length;
        this._refs.counter.textContent = `${length} / ${MAX_LENGTH}`;
        this._refs.counter.classList.toggle('aichat-counter--limit', length >= MAX_LENGTH);
    }

    _submit() {
        const message = this._refs.input.value.trim();
        if (this._busy || message === '' || message.length > MAX_LENGTH || !this._hasConsent()) {
            return;
        }
        this._refs.input.value = '';
        this._updateCounter();
        this._ask(message);
    }

    _setBusy(busy) {
        this._busy = busy;
        this._refs.send.disabled = busy;
        this._refs.loading.hidden = !busy;
        this._refs.messages.setAttribute('aria-busy', busy ? 'true' : 'false');
    }

    // --- Request and stream ---------------------------------------------------------------------

    async _ask(message) {
        this._abort();
        const controller = new AbortController();
        this._controller = controller;
        this._setBusy(true);

        this._appendUserMessage(message);
        const state = createTurnState();
        const element = this._appendAssistantMessage();

        try {
            await this._stream(message, state, element, controller.signal);
        } catch {
            if (!state.finished && !controller.signal.aborted) {
                this._fail(state);
            }
        }
        if (!state.finished && !controller.signal.aborted) {
            this._fail(state); // stream ended without "done" or "error"
        }

        this._finishTurn(state, element, controller);
    }

    async _stream(message, state, element, signal) {
        const response = await fetch(this.options.endpoint, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'text/event-stream',
                'sw-access-key': this.options.accessKey,
            },
            body: JSON.stringify({ sessionId: sessionIdFrom(this._sessionStorage(), window.crypto), message }),
            signal,
        });

        const contentType = response.headers.get('Content-Type') || '';
        if (!contentType.includes('text/event-stream') || !response.body) {
            this._fail(state); // e.g. HTTP 400 as JSON error of the Store API
            return;
        }

        await readEventStream(response.body.getReader(), (event) => {
            if (signal.aborted) {
                return false;
            }
            applyEvent(state, event);
            this._renderAssistant(element, state);

            return !state.finished;
        });
    }

    _fail(state) {
        state.finished = true;
        state.error = { code: '', message: '' };
    }

    _finishTurn(state, element, controller) {
        this._renderAssistant(element, state);
        if (this._controller === controller) {
            this._controller = null;
            this._setBusy(false);
        }
        this._announce(state);
        this._remember({ role: 'assistant', blocks: state.blocks, status: state.status, error: state.error });
    }

    _abort() {
        if (this._controller !== null && this._controller !== undefined) {
            this._controller.abort();
            this._controller = null;
            this._setBusy(false);
        }
    }

    // --- Messages -------------------------------------------------------------------------------

    _appendUserMessage(text) {
        const element = this._messageElement('user', 'you');
        const body = document.createElement('p');
        body.className = 'aichat-text';
        body.textContent = text;
        element.appendChild(body);
        this._remember({ role: 'user', text });
        this._scrollToEnd();
    }

    _appendAssistantMessage() {
        const element = this._messageElement('assistant', 'assistant');
        this._scrollToEnd();

        return element;
    }

    _messageElement(role, labelKey) {
        const element = document.createElement('div');
        element.className = `aichat-message aichat-message--${role}`;
        const author = document.createElement('span');
        author.className = 'visually-hidden';
        author.textContent = this._label(labelKey);
        element.appendChild(author);
        this._refs.messages.appendChild(element);

        return element;
    }

    _renderAssistant(element, state) {
        while (element.childNodes.length > 1) {
            element.removeChild(element.lastChild); // keep the author label
        }
        (state.blocks || []).forEach((block) => {
            const node = this._blockElement(block);
            if (node !== null) {
                element.appendChild(node);
            }
        });
        const notice = this._noticeElement(state);
        if (notice !== null) {
            element.appendChild(notice);
        }
        this._scrollToEnd();
    }

    _blockElement(block) {
        if (block.type === 'text') {
            return this._textElement(block.text);
        }
        if (block.type === 'products') {
            return this._productsElement(block.items || []);
        }
        if (block.type === 'citations') {
            return this._citationsElement(block.items || []);
        }

        return null;
    }

    _textElement(text) {
        const container = document.createElement('div');
        container.className = 'aichat-text';
        parseAnswerText(text).forEach((block) => {
            if (block.type === 'p') {
                const paragraph = document.createElement('p');
                block.lines.forEach((line, index) => {
                    if (index > 0) {
                        paragraph.appendChild(document.createElement('br'));
                    }
                    this._appendInline(paragraph, line);
                });
                container.appendChild(paragraph);
                return;
            }
            const list = document.createElement(block.type);
            block.items.forEach((item) => {
                const entry = document.createElement('li');
                this._appendInline(entry, item);
                list.appendChild(entry);
            });
            container.appendChild(list);
        });

        return container;
    }

    _appendInline(parent, parts) {
        parts.forEach((part) => {
            let node = document.createTextNode(part.text);
            if (part.em) {
                const em = document.createElement('em');
                em.appendChild(node);
                node = em;
            }
            if (part.strong) {
                const strong = document.createElement('strong');
                strong.appendChild(node);
                node = strong;
            }
            parent.appendChild(node);
        });
    }

    _productsElement(items) {
        const list = document.createElement('ul');
        list.className = 'aichat-products';
        list.setAttribute('aria-label', this._label('products'));
        items.forEach((item) => {
            const entry = document.createElement('li');
            entry.className = 'aichat-product';
            const url = safeHttpUrl(item.url);
            const name = document.createElement(url !== null ? 'a' : 'span');
            name.className = 'aichat-product-name';
            name.textContent = String(item.name || '');
            if (url !== null) {
                name.href = url;
                name.rel = 'noopener';
            }
            entry.appendChild(name);
            const price = formatPrice(item.price, item.currency, document.documentElement.lang);
            if (price !== '') {
                const priceElement = document.createElement('span');
                priceElement.className = 'aichat-product-price';
                priceElement.textContent = price;
                entry.appendChild(priceElement);
            }
            list.appendChild(entry);
        });

        return list;
    }

    _citationsElement(items) {
        const container = document.createElement('div');
        container.className = 'aichat-citations';
        const heading = document.createElement('p');
        heading.className = 'aichat-citations-title';
        heading.textContent = this._label('citations');
        container.appendChild(heading);
        const list = document.createElement('ul');
        items.forEach((item) => {
            const url = safeHttpUrl(item.url);
            if (url === null) {
                return;
            }
            const entry = document.createElement('li');
            const link = document.createElement('a');
            link.href = url;
            link.rel = 'noopener';
            link.textContent = String(item.title || url);
            entry.appendChild(link);
            list.appendChild(entry);
        });
        container.appendChild(list);

        return container;
    }

    /** Short notice for an error or a "done" status other than "ok"; null otherwise. */
    _noticeElement(state) {
        const text = this._noticeText(state);
        if (text === '') {
            return null;
        }
        const notice = document.createElement('p');
        notice.className = state.error ? 'aichat-notice aichat-notice--error' : 'aichat-notice';
        notice.textContent = text;

        return notice;
    }

    _noticeText(state) {
        if (state.error) {
            return state.error.message || this._label('errorGeneric');
        }
        const key = STATUS_LABELS[state.status];

        return key ? this._label(key) : '';
    }

    /** Reads the finished answer (or the notice) once to screen readers. */
    _announce(state) {
        const parts = [this._label('assistant')];
        const text = (state.blocks || []).filter((block) => block.type === 'text').map((block) => block.text).join(' ');
        if (text.trim() !== '') {
            parts.push(text);
        }
        const notice = this._noticeText(state);
        if (notice !== '') {
            parts.push(notice);
        }
        this._refs.live.textContent = parts.join(': ');
    }

    _scrollToEnd() {
        const { messages } = this._refs;
        messages.scrollTop = messages.scrollHeight;
    }

    // --- History of the tab ---------------------------------------------------------------------

    _remember(entry) {
        this._history.push(entry);
        this._history = this._history.slice(-MAX_HISTORY);
        try {
            const storage = this._sessionStorage();
            if (storage) {
                storage.setItem(HISTORY_KEY, JSON.stringify(this._history));
            }
        } catch {
            // Without storage the history lasts as long as the page.
        }
    }

    _restoreHistory() {
        let entries = [];
        try {
            const storage = this._sessionStorage();
            const parsed = JSON.parse((storage && storage.getItem(HISTORY_KEY)) || '[]');
            entries = Array.isArray(parsed) ? parsed.slice(-MAX_HISTORY) : [];
        } catch {
            entries = [];
        }

        entries.forEach((entry) => this._restoreEntry(entry));
    }

    _restoreEntry(entry) {
        if (entry === null || typeof entry !== 'object') {
            return;
        }
        if (entry.role === 'user' && typeof entry.text === 'string') {
            this._appendUserMessage(entry.text);
            return;
        }
        if (entry.role === 'assistant' && Array.isArray(entry.blocks)) {
            const state = {
                blocks: entry.blocks.filter((block) => block !== null && typeof block === 'object'),
                status: typeof entry.status === 'string' ? entry.status : null,
                error: entry.error && typeof entry.error === 'object' ? { message: String(entry.error.message || '') } : null,
            };
            this._renderAssistant(this._appendAssistantMessage(), state);
            this._history.push({ role: 'assistant', blocks: state.blocks, status: state.status, error: state.error });
        }
    }

    _sessionStorage() {
        try {
            return window.sessionStorage;
        } catch {
            return null;
        }
    }

    _label(key) {
        const labels = this.options.labels || {};

        return typeof labels[key] === 'string' ? labels[key] : '';
    }
}
