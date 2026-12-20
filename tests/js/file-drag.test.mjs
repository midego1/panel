import assert from 'node:assert/strict';
import test from 'node:test';
import {
    carriesFiles,
    createDeployDrop,
    createFileDropZone,
    dragDepth,
    listenForAssistantDrops,
    onlyNonImages,
    overAssistant,
    overlayInset,
} from '../../resources/js/lib/fileDrag.ts';
import { attachImages } from '../../resources/js/lib/imageAttach.ts';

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

// Stand-ins for what the browser hands the handlers.
const page = { closest: () => null };
const panel = {
    closest: (selector) => (selector === '[data-assistant-drop]' ? {} : null),
};

function drag({ target = page, types = ['Files'], items, files = [] } = {}) {
    return {
        target,
        dataTransfer: { types, items, files, dropEffect: '' },
        defaultPrevented: false,
        preventDefault() {
            this.defaultPrevented = true;
        },
    };
}

const image = (name = 'a.png') => ({ name, type: 'image/png' });
const zip = (name = 'a.zip') => ({ name, type: 'application/zip' });
// An attach target over a list, the way the panel's composer list is read and written.
const into = (list) => ({
    count: () => list.length,
    add: (src) => list.push(src),
});
const asItems = (files) => files.map((f) => ({ kind: 'file', type: f.type }));

function deployDrop(overrides = {}) {
    const calls = { changes: [], dropped: [] };
    const target = createDeployDrop({
        canManage: () => true,
        dialogOpen: () => false,
        onChange: (dragging) => calls.changes.push(dragging),
        onDrop: (data) => calls.dropped.push(data),
        ...overrides,
    });

    return { ...target, calls };
}

await test('the zone is over while a drag crosses its children, and clears on the last leave', () => {
    const states = [];
    const zone = createFileDropZone(
        () => {},
        {},
        (s) => states.push(s.over),
    );

    zone.onDragenter(drag());
    zone.onDragenter(drag()); // onto a child: the child's enter comes first
    zone.onDragleave(drag()); // out of the zone's own element
    assert.equal(zone.over, true, 'still over: the child holds it');

    zone.onDragleave(drag());
    assert.equal(zone.over, false);
    assert.deepEqual(states, [true, true, true, false]);
});

await test('the zone ignores drags that carry no files', () => {
    const zone = createFileDropZone(() => assert.fail('no files'));
    const text = drag({ types: ['text/plain'] });

    zone.onDragenter(text);
    zone.onDragover(text);
    zone.onDrop(text);
    assert.equal(zone.over, false);
    assert.equal(
        text.defaultPrevented,
        false,
        'a text drop is left to the browser',
    );
});

await test('a drop on the zone hands over the files and ends the drag', () => {
    const got = [];
    const zone = createFileDropZone((files) => got.push(files));
    const files = [image('a.png'), image('b.png')];

    zone.onDragenter(drag({ target: panel, files }));
    zone.onDragenter(drag({ target: panel, files }));
    const drop = drag({ target: panel, files });
    zone.onDrop(drop);

    assert.deepEqual(got, [files]);
    assert.equal(drop.defaultPrevented, true);
    assert.equal(
        zone.over,
        false,
        'depth is reset, not left covering the composer',
    );

    // The next drag starts from zero: one enter and one leave clear it.
    zone.onDragenter(drag({ files }));
    zone.onDragleave(drag({ files }));
    assert.equal(zone.over, false, 'no leftover count covers the composer');
});

await test('images over an images-only zone get the copy cursor', () => {
    const zone = createFileDropZone(() => {}, { imagesOnly: true });
    const files = [image()];
    const over = drag({ files, items: asItems(files) });

    zone.onDragenter(drag({ files, items: asItems(files) }));
    zone.onDragover(over);
    assert.equal(zone.refused, false);
    assert.equal(over.dataTransfer.dropEffect, 'copy');
    assert.equal(over.defaultPrevented, true);
});

await test('files that are not images are refused while over an images-only zone', () => {
    const got = [];
    const zone = createFileDropZone((files) => got.push(files), {
        imagesOnly: true,
    });
    const files = [zip()];

    zone.onDragenter(drag({ files, items: asItems(files) }));
    assert.equal(zone.over, true);
    assert.equal(zone.refused, true);

    const over = drag({ files, items: asItems(files) });
    zone.onDragover(over);
    assert.equal(over.dataTransfer.dropEffect, 'none');

    // Leaving clears the refusal.
    zone.onDragleave(drag());
    assert.equal(zone.over, false);
    assert.equal(zone.refused, false);

    // A drop still reaches the handler, which tells the person why nothing was attached.
    zone.onDragenter(drag({ files, items: asItems(files) }));
    zone.onDrop(drag({ files }));
    assert.deepEqual(got, [files]);
    assert.equal(zone.refused, false);
});

await test('a mixed drag is not refused: the images go in', () => {
    const zone = createFileDropZone(() => {}, { imagesOnly: true });
    const files = [zip(), image()];

    zone.onDragenter(drag({ files, items: asItems(files) }));
    assert.equal(zone.refused, false);
});

await test('images dropped on the panel are attached, and others are rejected with a note', async () => {
    const read = async (file) => `data:${file.name}`;
    const attached = [];

    assert.equal(
        await attachImages(
            [image('a.png'), image('b.png')],
            into(attached),
            4,
            read,
        ),
        null,
    );
    assert.deepEqual(attached, ['data:a.png', 'data:b.png']);

    // A file that is not an image is left out, and the images beside it still go in.
    assert.equal(
        await attachImages([zip(), image('c.png')], into(attached), 4, read),
        null,
    );
    assert.deepEqual(attached, ['data:a.png', 'data:b.png', 'data:c.png']);

    // Nothing in the drop is an image: nothing is attached, and the note says why.
    const none = [];
    assert.equal(
        await attachImages([zip()], into(none), 4, read),
        'only-images',
    );
    assert.deepEqual(none, []);
    assert.equal(await attachImages([], into(none), 4, read), null);
});

await test('attaching stops at the limit, and an unreadable image is skipped', async () => {
    const attached = ['x', 'y', 'z'];
    const read = async (file) => `data:${file.name}`;

    assert.equal(
        await attachImages(
            [image('a.png'), image('b.png')],
            into(attached),
            4,
            read,
        ),
        'limit',
    );
    assert.deepEqual(attached, ['x', 'y', 'z', 'data:a.png']);

    const broken = [];
    const flaky = async (file) => {
        if (file.name === 'bad.png') throw new Error('no');

        return `data:${file.name}`;
    };
    assert.equal(
        await attachImages(
            [image('bad.png'), image('ok.png')],
            into(broken),
            4,
            flaky,
        ),
        'unreadable',
    );
    assert.deepEqual(broken, ['data:ok.png']);
});

await test('a drag from the page shows the deploy overlay, and a drop on the page opens deploy', () => {
    const { onEnter, onOver, onDrop, calls } = deployDrop();
    const files = [zip()];

    onEnter(drag({ files }));
    assert.deepEqual(calls.changes, [true]);

    const over = drag({ files });
    onOver(over);
    assert.equal(over.dataTransfer.dropEffect, 'copy');
    assert.equal(over.defaultPrevented, true);

    const drop = drag({ files });
    onDrop(drop);
    assert.deepEqual(calls.changes, [true, false]);
    assert.deepEqual(calls.dropped, [drop.dataTransfer]);
    assert.equal(drop.defaultPrevented, true);
});

await test('dragging from the page into the panel takes the overlay down, and a drop there is not a deploy', () => {
    const { onEnter, onOver, onLeave, onDrop, calls } = deployDrop();
    const zone = createFileDropZone(() => {}, { imagesOnly: true });
    const files = [image()];

    // The drag comes in over the page.
    onEnter(drag({ files, items: asItems(files) }));
    assert.deepEqual(calls.changes, [true]);

    // It crosses into the panel: the page's leave is skipped, the panel's enter ends the overlay.
    onLeave(drag({ target: panel, files }));
    assert.deepEqual(
        calls.changes,
        [true],
        'a leave inside the panel is skipped',
    );
    const entering = drag({ target: panel, files, items: asItems(files) });
    onEnter(entering);
    zone.onDragenter(entering);
    assert.deepEqual(calls.changes, [true, false]);
    assert.equal(zone.over, true, 'the panel shows its own drop state');

    // Over the panel the page no longer claims the drag.
    const over = drag({ target: panel, files });
    onOver(over);
    assert.equal(over.dataTransfer.dropEffect, '');

    // The drop lands in the panel: it attaches, and nothing opens the deploy dialog.
    const drop = drag({ target: panel, files });
    onDrop(drop);
    assert.deepEqual(calls.dropped, []);
    assert.equal(drop.defaultPrevented, false);
});

await test('a drop the panel already handled does not open deploy', () => {
    const { onEnter, onDrop, calls } = deployDrop();

    onEnter(drag());
    const drop = drag();
    drop.preventDefault();
    onDrop(drop);

    assert.deepEqual(calls.changes, [true, false]);
    assert.deepEqual(calls.dropped, []);
});

await test('a drop that lands in the panel after a drag began there ends the overlay', () => {
    const { onEnter, onDrop, calls } = deployDrop();

    onEnter(drag());
    onDrop(drag({ target: panel }));

    assert.deepEqual(calls.changes, [true, false]);
    assert.deepEqual(calls.dropped, []);
});

await test('crossing elements on the page keeps the overlay up until the drag leaves', () => {
    const { onEnter, onLeave, calls } = deployDrop();

    onEnter(drag());
    onEnter(drag());
    onLeave(drag());
    assert.deepEqual(calls.changes, [true]);
    onLeave(drag());
    assert.deepEqual(calls.changes, [true, false]);
});

await test('the page ignores a drag it should not take', () => {
    const noManage = deployDrop({ canManage: () => false });
    noManage.onEnter(drag());
    assert.deepEqual(noManage.calls.changes, []);

    const text = deployDrop();
    text.onEnter(drag({ types: ['text/plain'] }));
    assert.deepEqual(text.calls.changes, []);

    // Another dialog keeps its own drops.
    const dialog = deployDrop({ dialogOpen: () => true });
    dialog.onEnter(drag());
    assert.deepEqual(dialog.calls.changes, []);

    // Over, leave and drop do nothing when no drag was taken.
    const idle = deployDrop();
    const over = drag();
    idle.onOver(over);
    idle.onLeave(drag());
    idle.onDrop(drag());
    assert.equal(over.defaultPrevented, false);
    assert.deepEqual(idle.calls, { changes: [], dropped: [] });
});

await test('the window listeners are added once and every one is taken off again', () => {
    const added = [];
    const removed = [];
    const target = {
        addEventListener: (type, fn) => added.push([type, fn]),
        removeEventListener: (type, fn) => removed.push([type, fn]),
    };
    const { listen } = deployDrop();

    const stop = listen(target);
    assert.deepEqual(
        added.map(([type]) => type),
        ['dragenter', 'dragover', 'dragleave', 'drop'],
    );
    assert.deepEqual(removed, []);

    stop();
    assert.deepEqual(removed, added, 'the same functions come off');
});

await test('events on the window reach the handlers through listen', () => {
    const target = new EventTarget();
    const { listen, calls } = deployDrop();
    const send = (type, init) =>
        target.dispatchEvent(Object.assign(new Event(type), init));

    const stop = listen(target);
    send('dragenter', { dataTransfer: { types: ['Files'] } });
    assert.deepEqual(calls.changes, [true]);

    stop();
    send('dragenter', { dataTransfer: { types: ['Files'] } });
    send('drop', { dataTransfer: { types: ['Files'] } });
    assert.deepEqual(calls.changes, [true], 'nothing is heard after stop');
});

await test('images still being read when the message is sent land in the new list', async () => {
    let composer = [];
    const sent = [];
    const target = {
        count: () => composer.length,
        add: (src) => composer.push(src),
    };
    const read = async (file) => {
        // The message is sent while the first image is still being read.
        if (file.name === 'a.png') {
            sent.push(...composer);
            composer = [];
        }

        return `data:${file.name}`;
    };

    assert.equal(
        await attachImages(
            [image('a.png'), image('b.png'), image('c.png')],
            target,
            4,
            read,
        ),
        null,
    );
    assert.deepEqual(sent, []);
    assert.deepEqual(composer, ['data:a.png', 'data:b.png', 'data:c.png']);
});

await test('the limit counts the list as it is when each image is reached', async () => {
    let composer = ['x', 'y', 'z'];
    const target = {
        count: () => composer.length,
        add: (src) => composer.push(src),
    };
    const read = async (file) => {
        // The list is emptied while the first image is read, so the second still fits.
        if (file.name === 'a.png') composer = [];

        return `data:${file.name}`;
    };

    assert.equal(
        await attachImages([image('a.png'), image('b.png')], target, 4, read),
        null,
    );
    assert.deepEqual(composer, ['data:a.png', 'data:b.png']);
});

await test('a drop ends the count, so the next drag starts from zero', () => {
    const { onEnter, onLeave, onDrop, calls } = deployDrop();

    onEnter(drag());
    onEnter(drag());
    onDrop(drag());
    onEnter(drag());
    onLeave(drag());

    assert.deepEqual(calls.changes, [true, false, true, false]);
});

await test('a zone that takes any file does not refuse a zip', () => {
    const zone = createFileDropZone(() => {});
    const files = [zip()];
    const over = drag({ files, items: asItems(files) });

    zone.onDragenter(drag({ files, items: asItems(files) }));
    zone.onDragover(over);

    assert.equal(zone.over, true);
    assert.equal(zone.refused, false);
    assert.equal(over.dataTransfer.dropEffect, 'copy');
});

// Elements that bubble the way the DOM does, for the column Ask AI sits in and what is around it.
function element(parent = null, attributes = {}) {
    const listeners = new Map();
    const node = {
        parent,
        attributes: new Map(Object.entries(attributes)),
        setAttribute: (name, value) => node.attributes.set(name, value),
        removeAttribute: (name) => node.attributes.delete(name),
        matches: (selector) =>
            selector.split(',').some((part) => {
                const [, id, name] = part.trim().match(/^#(.+)$|^\[(.+)\]$/);

                return id
                    ? node.attributes.get('id') === id
                    : node.attributes.has(name);
            }),
        closest: (selector) =>
            node.matches(selector)
                ? node
                : (node.parent?.closest(selector) ?? null),
        addEventListener: (type, fn) =>
            listeners.set(type, [...(listeners.get(type) ?? []), fn]),
        removeEventListener: (type, fn) =>
            listeners.set(
                type,
                (listeners.get(type) ?? []).filter((other) => other !== fn),
            ),
        // Fires on this element and on every one above it.
        send(type, event) {
            event.target = node;
            for (let at = node; at; at = at.parent)
                at.heard(type).forEach((fn) => fn(event));

            return event;
        },
        heard: (type) => listeners.get(type) ?? [],
    };

    return node;
}

// The layout: the window, the page, and the Ask AI column with the panel inset from its edge.
function layout(columnAttributes) {
    const window = element();
    const page = element(window);
    const column = element(window, columnAttributes);
    const panel = element(element(column));
    const got = [];
    const zone = createFileDropZone((files) => got.push(files), {
        imagesOnly: true,
    });
    const deploy = deployDrop();
    deploy.listen(window);
    const stop = listenForAssistantDrops(panel, zone.listen);

    return { page, column, panel, zone, got, deploy, stop };
}

await test('a drop in the gap beside the Ask AI panel attaches and never opens deploy', () => {
    const { page, column, panel, zone, got, deploy } = layout({
        id: 'assistant-panel',
    });
    const files = [image()];
    const event = () => drag({ files, items: asItems(files) });

    page.send('dragenter', event());
    assert.deepEqual(deploy.calls.changes, [true]);

    // Into the 8px gap: the column itself is the target, outside the panel inside it.
    column.send('dragenter', event());
    page.send('dragleave', event());
    assert.deepEqual(deploy.calls.changes, [true, false]);
    assert.equal(zone.over, true);

    // Across the panel's edge and back, then dropped in the gap.
    panel.send('dragenter', event());
    column.send('dragleave', event());
    column.send('dragenter', event());
    panel.send('dragleave', event());
    assert.equal(zone.over, true);

    const over = column.send('dragover', event());
    assert.equal(over.dataTransfer.dropEffect, 'copy');
    const drop = column.send('drop', event());

    assert.deepEqual(got, [files]);
    assert.deepEqual(deploy.calls.dropped, []);
    assert.equal(drop.defaultPrevented, true, 'the browser does not open it');
    assert.equal(zone.over, false);
});

await test('the mobile sheet is the drop zone, and closing the panel takes it away', () => {
    const { column, got, stop } = layout({ 'data-assistant-sheet': '' });
    const files = [image()];

    column.send('drop', drag({ files }));
    assert.deepEqual(got, [files]);
    assert.equal(overAssistant(column), true);

    stop();
    column.send('drop', drag({ files }));
    assert.equal(got.length, 1, 'no listener is left behind');
    assert.equal(overAssistant(column), false, 'nor the mark');
});
