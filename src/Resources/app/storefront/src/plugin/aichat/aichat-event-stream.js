/**
 * Splits the text/event-stream of POST /store-api/ai-chat into events (no DOM).
 *
 * Follows the line rules of the SSE specification: lines end with LF, CRLF or CR; an empty line
 * dispatches the event; lines starting with ":" are comments; "data" lines are joined with "\n";
 * a block without data is no event. Chunks may end anywhere, also inside a line or a CRLF.
 */
export class EventStreamParser {
    constructor() {
        this._buffer = '';
        this._resetEvent();
    }

    /**
     * @param {string} chunk decoded text of one read
     * @returns {Array<{event: string, data: string}>} events completed by this chunk, in order
     */
    push(chunk) {
        this._buffer += chunk;
        const events = [];

        let match;
        while ((match = /\r\n|\r|\n/.exec(this._buffer)) !== null) {
            // A CR at the very end may be the first half of a CRLF split across chunks.
            if (match[0] === '\r' && match.index === this._buffer.length - 1) {
                break;
            }
            const line = this._buffer.slice(0, match.index);
            this._buffer = this._buffer.slice(match.index + match[0].length);
            const event = this._processLine(line);
            if (event !== null) {
                events.push(event);
            }
        }

        return events;
    }

    /**
     * End of the stream: an event without its closing empty line is dropped (like EventSource).
     *
     * @returns {Array<{event: string, data: string}>}
     */
    flush() {
        this._buffer = '';
        this._resetEvent();

        return [];
    }

    _processLine(line) {
        if (line === '') {
            return this._dispatch();
        }
        if (line.startsWith(':')) {
            return null;
        }

        const colon = line.indexOf(':');
        const field = colon === -1 ? line : line.slice(0, colon);
        let value = colon === -1 ? '' : line.slice(colon + 1);
        if (value.startsWith(' ')) {
            value = value.slice(1);
        }

        if (field === 'event') {
            this._eventType = value;
        } else if (field === 'data') {
            this._data.push(value);
        }

        return null;
    }

    _dispatch() {
        const event = this._data.length === 0 ? null : { event: this._eventType || 'message', data: this._data.join('\n') };
        this._resetEvent();

        return event;
    }

    _resetEvent() {
        this._eventType = '';
        this._data = [];
    }
}

/**
 * Reads a stream reader (response.body.getReader()) to its end and reports every event.
 *
 * @param {{read: function(): Promise<{done: boolean, value?: Uint8Array}>}} reader
 * @param {function({event: string, data: string}): (boolean|void)} onEvent return false to stop reading
 * @returns {Promise<void>}
 */
export async function readEventStream(reader, onEvent) {
    const decoder = new TextDecoder('utf-8');
    const parser = new EventStreamParser();

    for (;;) {
        const { done, value } = await reader.read();
        const text = done ? decoder.decode() : decoder.decode(value, { stream: true });
        for (const event of parser.push(text)) {
            if (onEvent(event) === false) {
                return;
            }
        }
        if (done) {
            parser.flush();

            return;
        }
    }
}
