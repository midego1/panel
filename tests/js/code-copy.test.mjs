import assert from 'node:assert/strict';
import test from 'node:test';
import { addCopyButtons, rawCode } from '../../resources/js/lib/codeCopy.ts';

const labels = { copy: 'Copy code', copied: 'Copied' };
const html =
    '<p>a</p><pre><code>one\n</code></pre><p>b</p><pre><code>two\n</code></pre>';

await test('every code block gets its own button, wrapped with the block', () => {
    const out = addCopyButtons(html, '3', null, labels);

    assert.equal(out.match(/<button/g)?.length, 2);
    assert.equal(out.match(/<div class="code-block">/g)?.length, 2);
    assert.equal(out.match(/<\/pre><\/div>/g)?.length, 2);
    assert.ok(out.includes('data-code-copy="3:0"'));
    assert.ok(out.includes('data-code-copy="3:1"'));
    assert.ok(out.includes('aria-label="Copy code" title="Copy code"'));
    assert.ok(!out.includes('data-copied'));
});

await test('only the copied block shows the copied state', () => {
    const out = addCopyButtons(html, '3', '3:1', labels);

    assert.equal(out.match(/data-copied/g)?.length, 1);
    assert.ok(
        out.includes('data-code-copy="3:1" data-copied aria-label="Copied"'),
    );
});

await test('an answer without code is left alone', () => {
    assert.equal(addCopyButtons('<p>hi</p>', '0', null, labels), '<p>hi</p>');
});

await test('the raw text loses only the newline that ends the fence', () => {
    assert.equal(rawCode('a\n  b\n'), 'a\n  b');
    assert.equal(rawCode('a\r\n'), 'a');
    assert.equal(rawCode('a\n\n'), 'a\n');
    assert.equal(rawCode('a'), 'a');
});
