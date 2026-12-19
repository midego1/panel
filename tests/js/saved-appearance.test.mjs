import assert from 'node:assert/strict';
import test from 'node:test';

import {
    followSavedAppearance,
    savedAppearance,
} from '../../resources/js/lib/savedAppearance.ts';

// Inertia loads as on a server, then listens on the document once there's a window.
globalThis.window = {};
globalThis.document = new EventTarget();

// Every save of the mode bumps the account's appearance_version.
let saves = 0;
const page = (appearance, version = ++saves, id = 1) => ({
    auth: {
        user: {
            id,
            appearance,
            appearance_version: version,
            // Saves within one second share a timestamp, so the version decides.
            updated_at: '2026-12-17T10:00:00.000000Z',
        },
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

await test('a cached page from the same second as a newer save still loses to it', () => {
    let browser = 'light';
    const applied = [];
    const first = page('dark');
    const second = page('light');
    followSavedAppearance(
        second,
        () => browser,
        (mode) => {
            applied.push(mode);
            browser = mode;
        },
    );

    visit('navigate', first);
    assert.deepEqual(applied, []);

    // The same account at the same version, as a partial reload brings it: still followed.
    visit('success', page('light', second.auth.user.appearance_version));
    assert.deepEqual(applied, []);
});

await test('another account signing in follows its own saves, even with a lower count', () => {
    let browser = 'light';
    const applied = [];
    followSavedAppearance(
        page('light', 9, 1),
        () => browser,
        (mode) => {
            applied.push(mode);
            browser = mode;
        },
    );

    const before = page('dark', 8, 1);
    visit('success', { auth: { user: null } });
    visit('success', page('dark', 2, 2));
    assert.deepEqual(applied, ['dark']);

    // Back to a page from the first account's history, older than its newest save: left alone.
    visit('navigate', page('light', 3, 2));
    visit('navigate', before);
    assert.deepEqual(applied, ['dark', 'light']);
});

await test('going back to an account from an older page restores that account’s newest mode', () => {
    let browser = 'light';
    const applied = [];
    followSavedAppearance(
        page('light', 9, 1),
        () => browser,
        (mode) => {
            applied.push(mode);
            browser = mode;
        },
    );

    // Account B signs in with a dark mode, then A comes back through an older cached page.
    visit('navigate', page('dark', 2, 2));
    assert.deepEqual(applied, ['dark']);

    visit('navigate', page('dark', 8, 1));
    assert.deepEqual(applied, ['dark', 'light']);
});

await test('staff viewing as someone keep their own browser’s mode, not the person’s', () => {
    let browser = 'light';
    const applied = [];
    const viewingAs = (props) => ({ ...props, viewingAs: { name: 'Sam' } });
    followSavedAppearance(
        viewingAs(page('dark', undefined, 77)),
        () => browser,
        (mode) => {
            applied.push(mode);
            browser = mode;
        },
    );
    assert.deepEqual(applied, []);

    visit('navigate', viewingAs(page('dark', undefined, 77)));
    visit('success', viewingAs(page('system', undefined, 77)));
    assert.deepEqual(applied, []);

    // Back as themselves, their own saved mode applies again.
    visit('success', page('dark', undefined, 78));
    assert.deepEqual(applied, ['dark']);
});
