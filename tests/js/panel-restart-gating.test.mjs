import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join } from 'node:path';
import test from 'node:test';

// The restarting screen's listeners are installed by the screen itself, when it
// is mounted and the edition allows it. These read the sources, since the
// components need the browser: what they check is where nothing reaches them.

const js = new URL('../../resources/js/', import.meta.url).pathname;
const read = (path) => readFileSync(join(js, path), 'utf8');

function sources(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);

        return statSync(path).isDirectory()
            ? sources(path)
            : /\.(ts|vue)$/.test(name)
              ? [path]
              : [];
    });
}

await test('the app entry does not install the listeners for every page', () => {
    const app = read('app.ts');
    assert.doesNotMatch(
        app,
        /usePanelRestart|installPanelRestart|PanelRestart/,
    );
});

await test('only the screen installs the listeners, and only for a self-hosted panel', () => {
    const users = sources(js)
        .filter((path) =>
            /installPanelRestart/.test(readFileSync(path, 'utf8')),
        )
        .map((path) => path.slice(js.length))
        .sort();
    assert.deepEqual(users, [
        'components/PanelRestartScreen.vue',
        'composables/usePanelRestart.ts',
    ]);

    const screen = read('components/PanelRestartScreen.vue');
    assert.match(screen, /selfHostedEdition === true/);
    // The edition flag decides, and unmounting takes the listeners off.
    assert.match(screen, /installPanelRestart\(\)/);
    assert.match(screen, /onBeforeUnmount\([\s\S]*uninstall\?\.\(\)/);
});

await test('only the frame around a laid-out page mounts the screen', () => {
    const mounts = sources(js)
        .filter((path) => /PanelRestartScreen/.test(readFileSync(path, 'utf8')))
        .map((path) => path.slice(js.length))
        .sort();
    assert.deepEqual(mounts, ['layouts/ViewingAsFrame.vue']);

    // The frame is only put around pages that pick a layout.
    const app = read('app.ts');
    assert.match(
        app,
        /layout === null\s*\?\s*null\s*:\s*\[ViewingAsFrame,/,
        'a page with no layout gets no frame',
    );
});

await test('public status pages, their embeds and the other pages without a layout get no frame', () => {
    const app = read('app.ts');
    const picks = app.slice(
        app.indexOf('function pickLayout'),
        app.indexOf('return AdminLayout'),
    );
    const bare = picks.slice(0, picks.indexOf('return null'));
    for (const prefix of ['status/', 'errors/', 'themes/', 'survey/']) {
        assert.ok(
            bare.includes(`name.startsWith('${prefix}')`),
            `${prefix} has no layout`,
        );
    }

    // Both status pages (the page and its embed) pick no layout of their own
    // and never reach for the screen or the listeners.
    for (const page of ['status/Show.vue', 'status/Embed.vue']) {
        const source = read(`pages/${page}`);
        assert.doesNotMatch(
            source,
            /ViewingAsFrame|PanelRestartScreen|usePanelRestart|installPanelRestart/,
            page,
        );
        assert.doesNotMatch(source, /defineOptions\(\{[^}]*layout/, page);
    }
});
