import assert from 'node:assert/strict';
import test from 'node:test';
import {
    carriesFiles,
    dragDepth,
    onlyNonImages,
    overAssistant,
    overlayInset,
} from '../../resources/js/lib/fileDrag.ts';

await test('only drags that carry files count', () => {
    assert.equal(carriesFiles(['Files']), true);
    assert.equal(carriesFiles(['text/plain', 'Files']), true);
    assert.equal(carriesFiles(['text/uri-list']), false);
    assert.equal(carriesFiles(null), false);
    assert.equal(carriesFiles(undefined), false);
});

await test('a drag is over the Ask AI panel when the target sits inside it', () => {
    const inside = {
        closest: (selector) =>
            selector === '[data-assistant-drop]' ? {} : null,
    };
    const outside = { closest: () => null };

    assert.equal(overAssistant(inside), true);
    assert.equal(overAssistant(outside), false);
    assert.equal(overAssistant(null), false);
    assert.equal(overAssistant({}), false);
});

await test('a zone stays active while enters outnumber leaves', () => {
    const depth = dragDepth();

    assert.equal(depth.active, false);

    // Into the zone, then onto a child: the child's enter comes before the zone's leave.
    depth.enter();
    depth.enter();
    assert.equal(depth.leave(), true);
    assert.equal(depth.active, true);

    // Out of the zone altogether.
    assert.equal(depth.leave(), false);
    assert.equal(depth.active, false);
});

await test('extra leaves never take the count below zero', () => {
    const depth = dragDepth();

    assert.equal(depth.leave(), false);
    depth.enter();
    assert.equal(depth.active, true);
});

await test('a drop resets the count', () => {
    const depth = dragDepth();

    depth.enter();
    depth.enter();
    depth.reset();
    assert.equal(depth.active, false);
});

await test('the deploy overlay stops where the open Ask AI panel starts', () => {
    assert.equal(
        overlayInset({ left: 980, width: 408, inert: false }, 1440),
        460,
    );
    assert.equal(
        overlayInset({ left: 672, width: 716, inert: false }, 1440),
        768,
    );
});

await test('the deploy overlay covers the whole page with no open panel', () => {
    assert.equal(overlayInset(null, 1440), 0);
    assert.equal(overlayInset({ left: 1380, width: 8, inert: true }, 1440), 0);
    assert.equal(overlayInset({ left: 1440, width: 0, inert: false }, 1440), 0);
    assert.equal(
        overlayInset({ left: 1500, width: 100, inert: false }, 1440),
        0,
    );
});

await test('a drag of files that are all known not to be images is refused', () => {
    const file = (type) => ({ kind: 'file', type });

    assert.equal(onlyNonImages([file('application/zip')]), true);
    assert.equal(
        onlyNonImages([file('application/zip'), file('text/plain')]),
        true,
    );
    assert.equal(onlyNonImages([file('image/png')]), false);
    assert.equal(
        onlyNonImages([file('application/zip'), file('image/webp')]),
        false,
    );
    // A folder, or a file the browser can't name, might still be an image: let it in.
    assert.equal(onlyNonImages([file('')]), false);
    assert.equal(onlyNonImages([file('application/zip'), file('')]), false);
    assert.equal(
        onlyNonImages([{ kind: 'string', type: 'text/plain' }]),
        false,
    );
    assert.equal(onlyNonImages([]), false);
    assert.equal(onlyNonImages(null), false);
});
