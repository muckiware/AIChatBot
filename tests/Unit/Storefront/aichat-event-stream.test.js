/*
 * Task 5.3: Zerlegen des Ereignis-Stroms der Route POST /store-api/ai-chat (text/event-stream).
 * Aufruf: node --test "tests/Unit/Storefront/*.test.js" (siehe README, Abschnitt „Tests“).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { EventStreamParser, readEventStream } from '../../../src/Resources/app/storefront/src/plugin/aichat/aichat-event-stream.js';

/** Liefert die Stücke wie response.body.getReader(): je read() ein Uint8Array, dann done. */
function fakeReader(chunks) {
    const encoder = new TextEncoder();
    const queue = chunks.map((chunk) => (typeof chunk === 'string' ? encoder.encode(chunk) : chunk));

    return {
        async read() {
            return queue.length === 0 ? { done: true, value: undefined } : { done: false, value: queue.shift() };
        },
    };
}

test('ein Ereignis über mehrere Stücke (Zeile endet mitten im JSON) wird richtig zusammengesetzt', () => {
    const parser = new EventStreamParser();

    assert.deepEqual(parser.push('event: tok'), [], 'Ohne Zeilenende noch kein Ereignis.');
    assert.deepEqual(parser.push('en\ndata: {"t":"Hal'), [], 'Ohne Leerzeile noch kein Ereignis.');
    assert.deepEqual(parser.push('lo"}\n'), [], 'Erst die Leerzeile schließt das Ereignis ab.');
    assert.deepEqual(parser.push('\n'), [{ event: 'token', data: '{"t":"Hallo"}' }], 'Typ und vollständige Daten.');
});

test('CRLF und ein CR am Ende eines Stücks trennen die Zeilen nur einmal', () => {
    const parser = new EventStreamParser();

    const events = [
        ...parser.push('event: token\r\ndata: {"t":"a"}\r'),
        ...parser.push('\n\r\n'),
    ];

    assert.deepEqual(events, [{ event: 'token', data: '{"t":"a"}' }], 'Genau ein Ereignis, keine leere Zeile zu viel.');
});

test('mehrere Ereignisse in einem Stück kommen in ihrer Reihenfolge', () => {
    const parser = new EventStreamParser();

    const events = parser.push('event: token\ndata: {"t":"A"}\n\nevent: token\ndata: {"t":"B"}\n\nevent: done\ndata: {"status":"ok"}\n\n');

    assert.deepEqual(events.map((e) => e.event), ['token', 'token', 'done']);
    assert.equal(events[1].data, '{"t":"B"}');
});

test('Zeile event: ohne data: erzeugt kein Ereignis und gilt nicht für das nächste', () => {
    const parser = new EventStreamParser();

    const events = parser.push('event: products\n\ndata: {"t":"x"}\n\n');

    assert.deepEqual(events, [{ event: 'message', data: '{"t":"x"}' }], 'Das nächste Ereignis hat den Standardtyp message.');
});

test('Kommentarzeilen werden übersprungen', () => {
    const parser = new EventStreamParser();

    const events = parser.push(': keep-alive\nevent: token\n: noch ein Kommentar\ndata: {"t":"x"}\n\n: nur Kommentar\n\n');

    assert.deepEqual(events, [{ event: 'token', data: '{"t":"x"}' }], 'Ein Block nur aus Kommentaren ist kein Ereignis.');
});

test('data: über mehrere Zeilen wird mit Zeilenumbruch verbunden', () => {
    const parser = new EventStreamParser();

    const events = parser.push('event: token\ndata: {"t":\ndata:"zwei Zeilen"}\n\n');

    assert.deepEqual(events, [{ event: 'token', data: '{"t":\n"zwei Zeilen"}' }], 'Ein führendes Leerzeichen nach dem Doppelpunkt entfällt, sonst nichts.');
    assert.deepEqual(JSON.parse(events[0].data), { t: 'zwei Zeilen' });
});

test('flush liefert ein letztes Ereignis ohne abschließende Leerzeile nicht aus', () => {
    const parser = new EventStreamParser();

    parser.push('event: token\ndata: {"t":"x"}\n');

    assert.deepEqual(parser.flush(), [], 'Unvollständige Ereignisse am Ende des Stroms verwirft der Parser (wie EventSource).');
});

test('readEventStream liest alle Stücke und setzt ein geteiltes UTF-8-Zeichen richtig zusammen', async () => {
    const bytes = new TextEncoder().encode('event: token\ndata: {"t":"Grüße"}\n\nevent: done\ndata: {"status":"ok"}\n\n');
    const split = bytes.indexOf(0xc3) + 1; // mitten im „ü“
    const events = [];

    await readEventStream(fakeReader([bytes.slice(0, split), bytes.slice(split)]), (event) => events.push(event));

    assert.deepEqual(events, [
        { event: 'token', data: '{"t":"Grüße"}' },
        { event: 'done', data: '{"status":"ok"}' },
    ]);
});

test('readEventStream hört auf, sobald der Rückruf false liefert', async () => {
    const events = [];
    let reads = 0;
    const reader = fakeReader(['event: done\ndata: {}\n\n', 'event: token\ndata: {"t":"zu spät"}\n\n']);
    const counting = { read: () => { reads += 1; return reader.read(); } };

    await readEventStream(counting, (event) => { events.push(event); return event.event !== 'done'; });

    assert.equal(events.length, 1, 'Nach done werden keine weiteren Ereignisse gemeldet.');
    assert.equal(reads, 1, 'Kein weiteres Stück wird gelesen.');
});
