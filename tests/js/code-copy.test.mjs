import assert from 'node:assert/strict';
import test from 'node:test';
import {
    addCopyButtons,
    createCodeCopier,
    rawCode,
    showCopied,
} from '../../resources/js/lib/codeCopy.ts';
import { plainDashes } from '../../resources/js/lib/markdown.ts';

const labels = { copy: 'Copy code', copied: 'Copied' };
const html =
    '<p>a</p><pre><code>one\n</code></pre><p>b</p><pre><code>two\n</code></pre>';

await test('every code block gets its own button right after it', () => {
    const out = addCopyButtons(html, '3', labels);

    assert.equal(out.match(/<button/g)?.length, 2);
    assert.equal(out.match(/<div class="code-block">/g)?.length, 2);
    assert.equal(out.match(/<\/button><\/div>/g)?.length, 2);
    assert.ok(out.includes('data-code-copy="3:0"'));
    assert.ok(out.includes('data-code-copy="3:1"'));
    assert.ok(out.includes('aria-label="Copy code" title="Copy code"'));
    assert.ok(out.includes('<pre><code>one\n</code></pre><button'));
});

await test('an answer without code is left alone', () => {
    assert.equal(addCopyButtons('<p>hi</p>', '0', labels), '<p>hi</p>');
});

await test('a pre with attributes is not wrapped, so no stray closing tag', () => {
    const raw = '<div><pre class="x">a</pre></div>';

    assert.equal(addCopyButtons(raw, '0', labels), raw);
});

await test('showCopied swaps the label and state on the button in place', () => {
    const attributes = new Map();
    const button = {
        innerHTML: '',
        setAttribute: (name, value) => attributes.set(name, value),
        removeAttribute: (name) => attributes.delete(name),
    };

    showCopied(button, true, labels);
    assert.equal(attributes.get('aria-label'), 'Copied');
    assert.equal(attributes.get('title'), 'Copied');
    assert.ok(attributes.has('data-copied'));
    assert.ok(button.innerHTML.includes('M20 6 9 17'));

    showCopied(button, false, labels);
    assert.equal(attributes.get('aria-label'), 'Copy code');
    assert.ok(!attributes.has('data-copied'));
    assert.ok(!button.innerHTML.includes('M20 6 9 17'));
    assert.ok(button.innerHTML.includes('rect'));
});

await test('the raw text loses only the newline that ends the fence', () => {
    assert.equal(rawCode('a\n  b\n'), 'a\n  b');
    assert.equal(rawCode('a\r\n'), 'a');
    assert.equal(rawCode('a\n\n'), 'a\n');
    assert.equal(rawCode('a'), 'a');
});

await test('dashes are plain in prose and kept in code blocks', () => {
    assert.equal(plainDashes('<p>a — b – c d—e</p>'), '<p>a, b, c d-e</p>');
    assert.equal(
        plainDashes(
            '<p>a — b</p><pre><code>x — y – z\n</code></pre><p>c — d</p>',
        ),
        '<p>a, b</p><pre><code>x — y – z\n</code></pre><p>c, d</p>',
    );
});

// A small stand-in for one rendered answer: a root with code blocks, each with
// its own copy button. It records every write to anything but the button, so a
// test can tell whether the answer itself was touched.
function fakeAnswer(codes) {
    const writes = [];
    const root = {
        buttons: [],
        querySelector(selector) {
            const id = selector.match(/data-code-copy="([^"]+)"/)?.[1];
            return (
                this.buttons.find(
                    (b) => b.attrs.get('data-code-copy') === id,
                ) ?? null
            );
        },
    };
    codes.forEach((text, n) => {
        const pre = {
            textContent: text,
            scrollLeft: 40,
            set innerHTML(value) {
                writes.push(['pre.innerHTML', value]);
            },
        };
        const block = { querySelector: (tag) => (tag === 'pre' ? pre : null) };
        const attrs = new Map([['data-code-copy', `0:${n}`]]);
        const button = {
            attrs,
            innerHTML: '',
            parentElement: block,
            focused: true,
            getAttribute: (name) => attrs.get(name) ?? null,
            setAttribute: (name, value) => attrs.set(name, value),
            removeAttribute: (name) => attrs.delete(name),
            hasAttribute: (name) => attrs.has(name),
            closest: (selector) =>
                selector === '.assistant-prose' ? root : null,
        };
        root.buttons.push(button);
        root.pre = [...(root.pre ?? []), pre];
    });
    return { root, writes, buttons: root.buttons, pres: root.pre };
}

function copier(overrides = {}) {
    const copied = [];
    const timers = [];
    const instance = createCodeCopier({
        write: async (text) => {
            copied.push(text);
        },
        labels: () => labels,
        schedule: (run, delay) => timers.push({ run, delay, live: true }) - 1,
        cancel: (index) => {
            if (timers[index]) timers[index].live = false;
        },
        ...overrides,
    });

    return { instance, copied, timers };
}

await test('clicking copy puts the code on the clipboard exactly as written', async () => {
    const code = 'if (a) {\n\t  b();  \n}\n\n  // — kept\n';
    const { buttons } = fakeAnswer([code]);
    const { instance, copied } = copier();

    assert.equal(await instance.copy(buttons[0]), true);
    assert.deepEqual(copied, [rawCode(code)]);
    assert.equal(copied[0], 'if (a) {\n\t  b();  \n}\n\n  // — kept');
});

await test('each button copies its own block', async () => {
    const { buttons } = fakeAnswer(['one\n', 'two\n']);
    const { instance, copied } = copier();

    await instance.copy(buttons[1]);
    await instance.copy(buttons[0]);
    assert.deepEqual(copied, ['two', 'one']);
});

await test('the button shows Copied, then goes back after the delay', async () => {
    const { buttons } = fakeAnswer(['one\n']);
    const { instance, timers } = copier();

    await instance.copy(buttons[0]);
    assert.equal(buttons[0].attrs.get('aria-label'), 'Copied');
    assert.ok(buttons[0].attrs.has('data-copied'));
    assert.equal(timers.at(-1).delay, 2000);

    timers.at(-1).run();
    assert.equal(buttons[0].attrs.get('aria-label'), 'Copy code');
    assert.ok(!buttons[0].attrs.has('data-copied'));
});

await test('only the button changes: the answer, focus and scroll stay put', async () => {
    const { root, writes, buttons, pres } = fakeAnswer(['one\n']);
    const { instance, timers } = copier();
    const button = buttons[0];
    let replaced = false;
    root.replaceChildren = () => (replaced = true);
    Object.defineProperty(root, 'innerHTML', {
        set: () => {
            replaced = true;
        },
    });

    await instance.copy(button);
    instance.restore();
    timers.at(-1).run();

    assert.equal(replaced, false);
    assert.deepEqual(writes, []);
    assert.equal(root.buttons[0], button, 'the same button node is kept');
    assert.equal(button.focused, true);
    assert.equal(pres[0].scrollLeft, 40);
});

await test('copying another block clears the first one', async () => {
    const { buttons } = fakeAnswer(['one\n', 'two\n']);
    const { instance, timers } = copier();

    await instance.copy(buttons[0]);
    await instance.copy(buttons[1]);

    assert.ok(!buttons[0].attrs.has('data-copied'));
    assert.ok(buttons[1].attrs.has('data-copied'));
    assert.equal(timers[0].live, false, 'the first timer is cancelled');
});

await test('a refused clipboard leaves the button alone', async () => {
    const { buttons } = fakeAnswer(['one\n']);
    const { instance, timers } = copier({
        write: async () => {
            throw new Error('denied');
        },
    });

    assert.equal(await instance.copy(buttons[0]), false);
    assert.ok(!buttons[0].attrs.has('data-copied'));
    assert.equal(timers.length, 0);
});

await test('a button outside an answer, or without an id, copies nothing', async () => {
    const { buttons } = fakeAnswer(['one\n']);
    const { instance, copied } = copier();

    buttons[0].closest = () => null;
    assert.equal(await instance.copy(buttons[0]), false);

    buttons[0].closest = () => ({});
    buttons[0].attrs.delete('data-code-copy');
    assert.equal(await instance.copy(buttons[0]), false);
    assert.deepEqual(copied, []);
});

await test('restore puts Copied back on a button a new chunk rendered again', async () => {
    const { root, buttons } = fakeAnswer(['one\n']);
    const { instance } = copier();

    await instance.copy(buttons[0]);

    // The streamed chunk replaces the markup: a fresh button, in its old state.
    const fresh = {
        ...buttons[0],
        attrs: new Map([['data-code-copy', '0:0']]),
    };
    fresh.hasAttribute = (name) => fresh.attrs.has(name);
    fresh.setAttribute = (name, value) => fresh.attrs.set(name, value);
    fresh.removeAttribute = (name) => fresh.attrs.delete(name);
    root.buttons = [fresh];

    instance.restore();
    assert.ok(fresh.attrs.has('data-copied'));
    assert.equal(fresh.attrs.get('aria-label'), 'Copied');
});

await test('dispose cancels the pending reset', async () => {
    const { buttons } = fakeAnswer(['one\n']);
    const { instance, timers } = copier();

    await instance.copy(buttons[0]);
    instance.dispose();
    assert.equal(timers.at(-1).live, false);
});
