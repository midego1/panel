import assert from 'node:assert/strict';
import test from 'node:test';
import {
    machineTableColumns,
    machineTableFooterCells,
} from '../../resources/js/components/machines/machineTableColumns.ts';

const combinations = [
    { hasTags: false, showUsage: false },
    { hasTags: false, showUsage: true },
    { hasTags: true, showUsage: false },
    { hasTags: true, showUsage: true },
];

for (const { hasTags, showUsage } of combinations) {
    await test(`Machines footer columns line up with the header (tags=${hasTags}, usage=${showUsage})`, () => {
        const columns = machineTableColumns(hasTags, showUsage);
        const footer = machineTableFooterCells(hasTags, showUsage);

        assert.deepEqual(
            footer.map((cell) => cell.column),
            columns,
            'every footer cell stays in its header column',
        );
        assert.equal(
            footer.length,
            columns.length,
            'the footer spans every rendered column',
        );

        const column = (name) => columns.indexOf(name);
        const footerKey = (name) =>
            footer.find((cell) => cell.column === name)?.key;

        assert.equal(footerKey('machine'), 'count');
        assert.equal(footerKey('environment'), 'empty');
        assert.equal(footerKey('provider'), 'providers');
        assert.equal(footerKey('services'), 'services');
        assert.equal(footerKey('lastBackup'), 'lastBackup');
        assert.equal(footerKey('actions'), 'empty');

        if (hasTags) {
            assert.equal(footerKey('tags'), 'empty');
            assert.ok(column('tags') > column('environment'));
            assert.ok(column('tags') < column('provider'));
        } else {
            assert.equal(column('tags'), -1);
            assert.equal(footerKey('tags'), undefined);
        }

        for (const usage of ['cpu', 'memory', 'disk']) {
            if (showUsage) {
                assert.equal(footerKey(usage), usage);
                assert.ok(column(usage) > column('provider'));
                assert.ok(column(usage) < column('services'));
            } else {
                assert.equal(column(usage), -1);
                assert.equal(footerKey(usage), undefined);
            }
        }
    });
}
