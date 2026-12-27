/**
 * Turns the answer text of the model into a small, safe structure (no DOM, no HTML): paragraphs
 * (blank lines), bullet lists ("- ", "* "), numbered lists ("1. ", "1) ") and emphasis (**strong**,
 * *em*). The widget builds the elements from it with textContent, so nothing is read as markup.
 */

const BULLET = /^\s*[-*•]\s+(.*)$/;
const NUMBERED = /^\s*\d{1,3}[.)]\s+(.*)$/;
const EMPHASIS = /\*\*(?=\S)(.+?)(?<=\S)\*\*|\*(?=[^\s*])([^*]+?)(?<=\S)\*/g;

/**
 * @typedef {{text: string, strong: boolean, em: boolean}} Inline
 * @typedef {{type: 'p', lines: Inline[][]} | {type: 'ul'|'ol', items: Inline[][]}} Block
 */

/**
 * @param {unknown} text
 * @returns {Block[]}
 */
export function parseAnswerText(text) {
    if (typeof text !== 'string') {
        return [];
    }

    const blocks = [];
    let current = null;
    for (const line of text.split(/\r\n|\r|\n/)) {
        if (line.trim() === '') {
            current = null;
            continue;
        }

        const bullet = BULLET.exec(line);
        const numbered = bullet === null ? NUMBERED.exec(line) : null;
        const listType = bullet !== null ? 'ul' : (numbered !== null ? 'ol' : null);

        if (listType !== null) {
            if (current === null || current.type !== listType) {
                current = { type: listType, items: [] };
                blocks.push(current);
            }
            current.items.push(parseInline((bullet ?? numbered)[1].trim()));
            continue;
        }

        if (current === null || current.type !== 'p') {
            current = { type: 'p', lines: [] };
            blocks.push(current);
        }
        current.lines.push(parseInline(line.trim()));
    }

    return blocks;
}

/**
 * @param {string} line
 * @returns {Inline[]}
 */
export function parseInline(line) {
    const parts = [];
    let position = 0;

    for (const match of line.matchAll(EMPHASIS)) {
        pushText(parts, line.slice(position, match.index), false, false);
        if (match[1] !== undefined) {
            pushText(parts, match[1], true, false);
        } else {
            pushText(parts, match[2], false, true);
        }
        position = match.index + match[0].length;
    }
    pushText(parts, line.slice(position), false, false);

    return parts;
}

/**
 * Price in the currency of the event and the language of the customer.
 *
 * @param {unknown} value
 * @param {string} currency ISO 4217 code from the event
 * @param {string} locale e.g. document.documentElement.lang
 * @returns {string} '' without a valid number; only the number when the currency is not valid
 */
export function formatPrice(value, currency, locale) {
    if (typeof value !== 'number' || !Number.isFinite(value)) {
        return '';
    }
    const language = locale || undefined;
    try {
        return new Intl.NumberFormat(language, { style: 'currency', currency }).format(value);
    } catch {
        try {
            return new Intl.NumberFormat(language, { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(value);
        } catch {
            return value.toFixed(2);
        }
    }
}

function pushText(parts, text, strong, em) {
    if (text === '') {
        return;
    }
    const last = parts[parts.length - 1];
    if (last !== undefined && last.strong === strong && last.em === em) {
        last.text += text;

        return;
    }
    parts.push({ text, strong, em });
}
