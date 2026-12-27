/*
 * Task 5.3: Sitzungs-ID des Tabs (crypto.randomUUID, sonst eine erzeugte UUID nach demselben Muster).
 * Aufruf: node --test "tests/Unit/Storefront/*.test.js" (siehe README, Abschnitt „Tests“).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { createSessionId, isSessionId, sessionIdFrom } from '../../../src/Resources/app/storefront/src/plugin/aichat/aichat-session.js';

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;

/** sessionStorage-Ersatz im Speicher. */
function memoryStorage(initial = {}) {
    const values = { ...initial };

    return {
        values,
        getItem: (key) => (key in values ? values[key] : null),
        setItem: (key, value) => { values[key] = String(value); },
    };
}

test('createSessionId nimmt crypto.randomUUID, wenn vorhanden', () => {
    assert.equal(createSessionId({ randomUUID: () => '0f8fad5b-d9cb-469f-a165-70867728950e' }), '0f8fad5b-d9cb-469f-a165-70867728950e');
});

test('ohne randomUUID entsteht eine UUID Version 4 aus getRandomValues', () => {
    const id = createSessionId({ getRandomValues: (bytes) => bytes.fill(0xff) });

    assert.match(id, UUID, 'Gleiches Muster wie randomUUID (die Route akzeptiert UUIDs mit Bindestrichen).');
});

test('ganz ohne crypto entsteht trotzdem eine gültige UUID', () => {
    assert.match(createSessionId(undefined), UUID);
});

test('isSessionId erkennt UUIDs und lehnt anderes ab', () => {
    assert.equal(isSessionId('0F8FAD5B-D9CB-469F-A165-70867728950E'), true);
    assert.equal(isSessionId('meine-sitzung'), false);
    assert.equal(isSessionId(null), false);
});

test('sessionIdFrom speichert eine neue ID unter aichat-session und liefert sie danach wieder', () => {
    const storage = memoryStorage();
    const crypto = { randomUUID: () => '0f8fad5b-d9cb-469f-a165-70867728950e' };

    const first = sessionIdFrom(storage, crypto);
    const second = sessionIdFrom(storage, { randomUUID: () => 'anders' });

    assert.equal(first, '0f8fad5b-d9cb-469f-a165-70867728950e');
    assert.equal(storage.values['aichat-session'], first, 'Schlüssel aichat-session im sessionStorage des Tabs.');
    assert.equal(second, first, 'Im selben Tab bleibt die ID gleich.');
});

test('eine ungültige gespeicherte ID wird ersetzt', () => {
    const storage = memoryStorage({ 'aichat-session': '<script>' });

    const id = sessionIdFrom(storage, { randomUUID: () => '0f8fad5b-d9cb-469f-a165-70867728950e' });

    assert.equal(id, '0f8fad5b-d9cb-469f-a165-70867728950e');
});

test('ein gesperrter Speicher führt zu einer neuen ID ohne Abbruch', () => {
    const blocked = { getItem: () => { throw new Error('SecurityError'); }, setItem: () => { throw new Error('SecurityError'); } };

    assert.match(sessionIdFrom(blocked, undefined), UUID);
});
