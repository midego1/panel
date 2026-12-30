import assert from 'node:assert/strict';
import test from 'node:test';
import { fitTableColumns } from '../../resources/js/components/dash/tableFit.ts';

const column = (overrides = {}) => ({
    width: 200,
    minWidth: null,
    labelled: true,
    fill: false,
    collapse: null,
    ...overrides,
});

const sum = (values) => values.reduce((total, value) => total + value, 0);

await test('fitted columns fill the container without an empty strip', () => {
    const columns = [
        column({ width: 300, minWidth: 220, fill: true }),
        column({ width: 180, minWidth: 140 }),
        column({ width: 120, minWidth: 100, collapse: 1 }),
        column({ labelled: false, width: 48 }),
    ];

    const fitted = fitTableColumns(columns, 731);

    assert.deepEqual(fitted.hidden, [false, false, false, false]);
    assert.ok(Math.abs(sum(fitted.widths) - 1) < 0.0001);
    assert.equal(fitted.widths[0] > fitted.widths[1], true);
    assert.ok(fitted.widths[3] <= 0.25);
});

await test('optional columns hide in collapse order until the minimums fit', () => {
    const columns = [
        column({ width: 320, minWidth: 260 }),
        column({ width: 180, minWidth: 150, collapse: 2 }),
        column({ width: 200, minWidth: 170, collapse: 3 }),
        column({ width: 160, minWidth: 140, collapse: 1 }),
    ];

    const fitted = fitTableColumns(columns, 540);

    assert.deepEqual(fitted.hidden, [false, true, false, true]);
    assert.equal(fitted.widths[1], 0);
    assert.equal(fitted.widths[3], 0);
    assert.ok(Math.abs(sum(fitted.widths) - 1) < 0.0001);
});

await test('wide containers keep every column and grow flexible ones', () => {
    const columns = [
        column({ width: 320, minWidth: 220, fill: true }),
        column({ width: 180, minWidth: 140 }),
        column({ width: 160, minWidth: 140, collapse: 1 }),
    ];

    const fitted = fitTableColumns(columns, 1088);

    assert.deepEqual(fitted.hidden, [false, false, false]);
    assert.ok(Math.abs(sum(fitted.widths) - 1) < 0.0001);
    assert.equal(fitted.widths[0] > fitted.widths[1], true);
});
