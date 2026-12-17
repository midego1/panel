import assert from 'node:assert/strict';
import test from 'node:test';

import {
    followSavedAppearance,
    savedAppearance,
} from '../../resources/js/lib/savedAppearance.ts';

// Inertia loads as on a server, then listens on the document once there's a window.
globalThis.window = {};
globalThis.document = new EventTarget();

let clock = Date.parse('2026-12-17T10:00:00.000000Z');
const page = (appearance, at = (clock += 1000)) => ({
    auth: {
        user: { id: 1, appearance, updated_at: new Date(at).toISOString() },
    },
});

function visit(type, props) {
    document.dispatchEvent(
        new CustomEvent(`inertia:${type}`, { detail: { page: { props } } }),
    );
}

await test('only light, dark and system count as a saved mode', () => {
    assert.equal(savedAppearance(page('dark')), 'dark');
    assert.equal(savedAppearance(page('system')), 'system');
    assert.equal(savedAppearance(page(null)), null);
    assert.equal(savedAppearance(page('purple')), null);
    assert.equal(savedAppearance({ auth: { user: null } }), null);
    assert.equal(savedAppearance({}), null);
});

await test('the open page takes the mode saved on the account, on load and after a reload, without a new page', () => {
    let browser = 'light';
    const applied = [];
    followSavedAppearance(
        page('dark'),
        () => browser,
        (mode) => {
            applied.push(mode);
            browser = mode;
        },
    );
    assert.deepEqual(applied, ['dark']);

    // Ask AI's set_appearance_mode is followed by a partial reload of auth.
    visit('success', page('system'));
    assert.deepEqual(applied, ['dark', 'system']);

    // The same mode again, a page with nobody signed in, or nothing saved yet: left alone.
    visit('success', page('system'));
    visit('navigate', { auth: { user: null } });
    visit('navigate', page(null));
    assert.deepEqual(applied, ['dark', 'system']);

    visit('navigate', page('light'));
    assert.deepEqual(applied, ['dark', 'system', 'light']);
});

await test('a page from history or the prefetch cache, saved before the newest one seen, doesn’t bring an old mode back', () => {
    let browser = 'dark';
    const applied = [];
    const before = page('dark');
    followSavedAppearance(
        page('light'),
        () => browser,
        (mode) => {
            applied.push(mode);
            browser = mode;
        },
    );
    assert.deepEqual(applied, ['light']);

    visit('navigate', before);
    visit('success', before);
    assert.deepEqual(applied, ['light']);
});
