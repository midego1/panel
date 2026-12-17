import assert from 'node:assert/strict';
import test from 'node:test';
import {
    addCopyButtons,
    rawCode,
    showCopied,
} from '../../resources/js/lib/codeCopy.ts';
import { plainDashes } from '../../resources/js/lib/markdown.ts';

const labels = {
    copy: 'Copy code',
    copied: 'Copied',
    icon: '<path d="M1 1"/>',
};
const html =
    '<p>a</p><pre><code>one\n</code></pre><p>b</p><pre><code>two\n</code></pre>';

await test('every code block gets its own button, wrapped with the block', () => {
    const out = addCopyButtons(html, '3', labels);

    assert.equal(out.match(/<button/g)?.length, 2);
    assert.equal(out.match(/<div class="code-block">/g)?.length, 2);
    assert.equal(out.match(/<\/pre><\/div>/g)?.length, 2);
    assert.ok(out.includes('data-code-copy="3:0"'));
    assert.ok(out.includes('data-code-copy="3:1"'));
    assert.ok(out.includes('aria-label="Copy code" title="Copy code"'));
    assert.ok(out.includes('<pre><code>one\n</code></pre></div>'));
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
    assert.ok(button.innerHTML.includes('M1 1'));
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
