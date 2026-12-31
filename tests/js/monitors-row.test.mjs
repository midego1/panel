import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import test from 'node:test';

// Monitors.vue needs the browser to render, so read its markup: a long monitor
// name must not run over the Status column, and the address must give way
// before the name does.

const js = new URL('../../resources/js/', import.meta.url).pathname;
const source = readFileSync(join(js, 'pages/workspace/Monitors.vue'), 'utf8');

const row =
    source.match(
        /<DashTr\s+v-for="monitor in shown"[\s\S]*?(?=<DashTd>\s*<StatusBadge)/,
    )?.[0] ?? '';
const cell = row.match(/<DashTd first>[\s\S]*?<\/DashTd>/)?.[0] ?? '';
const anchor = cell.match(/<a\b[^>]*showHref\(monitor\)[^>]*>/)?.[0] ?? '';
const address = cell.match(/<span\b[^>]*font-ui-mono[^>]*>/)?.[0] ?? '';
const wrapper =
    cell.match(/<span\b[^>]*class="flex min-w-0 flex-1[^>]*>/)?.[0] ?? '';

await test('a monitor name ends in an ellipsis with the full name as its title', () => {
    assert.match(anchor, /\btruncate\b/);
    assert.match(anchor, /\bmin-w-0\b/);
    assert.match(anchor, /:title="monitor\.name"/);
    assert.doesNotMatch(anchor, /\bshrink-0\b/);
});

await test('the address gives way before the name when the cell runs out of room', () => {
    assert.match(address, /\btruncate\b/);
    assert.match(address, /shrink-\[999\]/);
    assert.match(wrapper, /\[contain:inline-size\]/);
    assert.doesNotMatch(cell, /max-w-\[200px\]/);
});

await test('the monitor column takes the spare width, not the checked column', () => {
    const monitorHead =
        source.match(
            /<DashTh\b[^>]*icon="monitors-fill"[^>]*>[\s\S]*?<\/DashTh>/,
        )?.[0] ?? '';
    const checkedHead =
        source.match(
            /<DashTh\b[^>]*>\s*\{\{\s*\$t\('Checked'\)\s*\}\}[\s\S]*?<\/DashTh>/,
        )?.[0] ?? '';

    assert.match(monitorHead, /\sfill[\s>]/);
    assert.match(monitorHead, /min-w-\[262px\]/);
    assert.match(checkedHead, /:width="126"/);
    assert.doesNotMatch(checkedHead, /\sfill[\s>]/);
});
