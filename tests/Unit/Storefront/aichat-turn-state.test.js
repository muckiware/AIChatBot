/*
 * Task 5.3: Verarbeitung der Ereignisse eines Dialogzugs zu Zustand (ohne DOM).
 * Aufruf: node --test "tests/Unit/Storefront/*.test.js" (siehe README, Abschnitt „Tests“).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { applyEvent, createTurnState } from '../../../src/Resources/app/storefront/src/plugin/aichat/aichat-turn-state.js';

const event = (type, data) => ({ event: type, data: typeof data === 'string' ? data : JSON.stringify(data) });

function play(...events) {
    const state = createTurnState();
    events.forEach((e) => applyEvent(state, e));

    return state;
}

test('ein neuer Zug ist leer und nicht beendet', () => {
    const state = createTurnState();

    assert.equal(state.text, '');
    assert.deepEqual(state.blocks, []);
    assert.equal(state.finished, false);
    assert.equal(state.status, null);
    assert.equal(state.error, null);
});

test('token-Ereignisse hängen Text an', () => {
    const state = play(event('token', { t: 'Wir haben ' }), event('token', { t: 'drei Grills.' }));

    assert.equal(state.text, 'Wir haben drei Grills.');
    assert.deepEqual(state.blocks, [{ type: 'text', text: 'Wir haben drei Grills.' }], 'Aufeinanderfolgende Textstücke bilden einen Block.');
    assert.equal(state.finished, false, 'Text allein beendet den Zug nicht.');
});

test('products sammelt Karten; nur Links mit http werden übernommen', () => {
    const state = play(
        event('products', { items: [
            { productId: 'p1', name: 'Kugelgrill', productNumber: 'SW1', link: 'https://shop.example/kugelgrill', price: 199.9, currency: 'EUR' },
            { productId: 'p2', name: 'Gasgrill', link: 'javascript:alert(1)', price: 299, currency: 'EUR' },
        ] }),
        event('products', { items: [{ productId: 'p3', name: 'Smoker', link: '/smoker', price: 'teuer', currency: 'EUR' }] }),
    );

    assert.deepEqual(state.products, [
        { name: 'Kugelgrill', url: 'https://shop.example/kugelgrill', price: 199.9, currency: 'EUR' },
        { name: 'Gasgrill', url: null, price: 299, currency: 'EUR' },
        { name: 'Smoker', url: null, price: null, currency: 'EUR' },
    ], 'Karten beider Ereignisse; unsichere Links und ungültige Preise werden null.');
});

test('citations sammelt Quellen mit Titel und URL; Einträge ohne http-URL entfallen', () => {
    const state = play(event('citations', { items: [
        { title: 'Versand', url: 'https://shop.example/versand' },
        { title: 'Böse', url: 'javascript:alert(1)' },
        { title: '', url: 'http://shop.example/agb' },
    ] }));

    assert.deepEqual(state.citations, [
        { title: 'Versand', url: 'https://shop.example/versand' },
        { title: 'http://shop.example/agb', url: 'http://shop.example/agb' },
    ], 'Ohne Titel zeigt die Quelle ihre URL.');
});

test('die Reihenfolge der Ereignisse bleibt in den Blöcken erhalten', () => {
    const state = play(
        event('token', { t: 'Ich suche.' }),
        event('products', { items: [{ name: 'Kugelgrill', link: 'https://shop.example/k', price: 10, currency: 'EUR' }] }),
        event('token', { t: 'Hier ' }),
        event('token', { t: 'sind sie.' }),
        event('citations', { items: [{ title: 'Versand', url: 'https://shop.example/versand' }] }),
        event('done', { status: 'ok', text: 'Ich suche.Hier sind sie.' }),
    );

    assert.deepEqual(state.blocks.map((b) => b.type), ['text', 'products', 'text', 'citations']);
    assert.equal(state.blocks[2].text, 'Hier sind sie.');
    assert.equal(state.blocks[1].items[0].name, 'Kugelgrill');
});

test('done beendet den Zug und merkt sich den Status', () => {
    const state = play(event('token', { t: 'Fertig' }), event('done', { status: 'time_limit', text: 'Fertig' }));

    assert.equal(state.finished, true);
    assert.equal(state.status, 'time_limit');
    assert.equal(state.error, null);
});

test('done ohne gültigen Status gilt als ok', () => {
    assert.equal(play(event('done', { status: 42 })).status, 'ok');
});

test('error setzt die Meldung und beendet den Zug', () => {
    const state = play(event('token', { t: 'Teil' }), event('error', { code: 'PROVIDER_UNAVAILABLE', message: 'Der Assistent ist gerade nicht erreichbar.' }));

    assert.equal(state.finished, true);
    assert.deepEqual(state.error, { code: 'PROVIDER_UNAVAILABLE', message: 'Der Assistent ist gerade nicht erreichbar.' });
    assert.equal(state.text, 'Teil', 'Bisheriger Text bleibt stehen.');
});

test('error ohne Meldung hat eine leere Meldung (das Widget nimmt dann seinen allgemeinen Text)', () => {
    assert.deepEqual(play(event('error', {})).error, { code: '', message: '' });
});

test('Ereignisse nach dem Ende ändern nichts mehr', () => {
    const state = play(event('done', { status: 'ok' }), event('token', { t: 'zu spät' }), event('error', { message: 'x' }));

    assert.equal(state.text, '');
    assert.equal(state.error, null);
    assert.equal(state.status, 'ok');
});

test('Daten mit unerwartetem JSON führen zu keinem Abbruch', () => {
    const state = createTurnState();
    const odd = [
        event('token', '"nur ein String"'),
        event('token', '[1,2,3]'),
        event('token', 'null'),
        event('token', '{kaputt'),
        event('token', { t: 42 }),
        event('products', { items: 'keine Liste' }),
        event('products', { items: [null, 7, 'x', ['a']] }),
        event('citations', '12'),
        event('unbekannt', { t: 'x' }),
        { event: 'token', data: undefined },
    ];

    assert.doesNotThrow(() => odd.forEach((e) => applyEvent(state, e)));
    assert.equal(state.text, '');
    assert.deepEqual(state.products, []);
    assert.deepEqual(state.citations, []);
    assert.deepEqual(state.blocks, [], 'Unbrauchbare Ereignisse erzeugen keine Blöcke.');
    assert.equal(state.finished, false);

    applyEvent(state, event('token', { t: 'Weiter geht es.' }));
    assert.equal(state.text, 'Weiter geht es.', 'Danach werden Ereignisse normal verarbeitet.');
});

test('done mit Daten, die kein Objekt sind, beendet den Zug trotzdem', () => {
    const state = play(event('done', '"ok"'));

    assert.equal(state.finished, true, 'Das Ende des Zugs geht nicht verloren.');
    assert.equal(state.status, 'ok');
});
