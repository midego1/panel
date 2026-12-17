import assert from 'node:assert/strict';
import test from 'node:test';
import {
    carriesFiles,
    dragDepth,
    overAssistant,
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
