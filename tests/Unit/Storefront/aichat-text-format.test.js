/*
 * Task 5.3: Antworttext als reiner Text mit Absätzen, Listen und Hervorhebungen; Preise über Intl.
 * Aufruf: node --test "tests/Unit/Storefront/*.test.js" (siehe README, Abschnitt „Tests“).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { formatPrice, parseAnswerText } from '../../../src/Resources/app/storefront/src/plugin/aichat/aichat-text-format.js';

const plain = (text) => ({ text, strong: false, em: false });

test('Leerzeilen trennen Absätze, einfache Zeilenumbrüche bleiben im Absatz', () => {
    assert.deepEqual(parseAnswerText('Erste Zeile\nzweite Zeile\n\n\nNeuer Absatz'), [
        { type: 'p', lines: [[plain('Erste Zeile')], [plain('zweite Zeile')]] },
        { type: 'p', lines: [[plain('Neuer Absatz')]] },
    ]);
});

test('Zeilen mit - oder * werden eine Liste, mit Zahl und Punkt eine nummerierte Liste', () => {
    assert.deepEqual(parseAnswerText('Auswahl:\n- Kugelgrill\n* Gasgrill\n\n1. Erstens\n2) Zweitens'), [
        { type: 'p', lines: [[plain('Auswahl:')]] },
        { type: 'ul', items: [[plain('Kugelgrill')], [plain('Gasgrill')]] },
        { type: 'ol', items: [[plain('Erstens')], [plain('Zweitens')]] },
    ]);
});

test('**fett** und *kursiv* werden Hervorhebungen, nicht geschlossene Sterne bleiben Text', () => {
    assert.deepEqual(parseAnswerText('Der **Kugelgrill** ist *sehr* gut, 3 * 4 = 12'), [
        { type: 'p', lines: [[
            plain('Der '),
            { text: 'Kugelgrill', strong: true, em: false },
            plain(' ist '),
            { text: 'sehr', strong: false, em: true },
            plain(' gut, 3 * 4 = 12'),
        ]] },
    ]);
});

test('HTML im Text bleibt reiner Text', () => {
    assert.deepEqual(parseAnswerText('<img src=x onerror=alert(1)> **<b>**'), [
        { type: 'p', lines: [[plain('<img src=x onerror=alert(1)> '), { text: '<b>', strong: true, em: false }]] },
    ], 'Das Widget setzt die Stücke über textContent; hier wird nichts als Markup gedeutet.');
});

test('leerer Text ergibt keine Blöcke', () => {
    assert.deepEqual(parseAnswerText('  \n\n '), []);
    assert.deepEqual(parseAnswerText(undefined), []);
});

test('formatPrice formatiert in der Währung des Ereignisses und der Sprache des Kunden', () => {
    assert.equal(formatPrice(1199.5, 'EUR', 'de-DE').replace(/\s/g, ' '), '1.199,50 €');
    assert.equal(formatPrice(5, 'GBP', 'en-GB'), '£5.00');
});

test('formatPrice liefert ohne gültigen Preis oder mit ungültiger Währung einen leeren Text bzw. die Zahl', () => {
    assert.equal(formatPrice(null, 'EUR', 'de-DE'), '');
    assert.equal(formatPrice(Number.NaN, 'EUR', 'de-DE'), '');
    assert.equal(formatPrice(5, 'kein Code', 'de-DE'), '5,00', 'Ohne gültigen Währungscode nur die Zahl.');
});
