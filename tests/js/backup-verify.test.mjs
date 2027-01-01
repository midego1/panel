import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import test from 'node:test';
import {
    verifyLabel,
    verifyTitle,
} from '../../resources/js/components/backups/backups.ts';

const js = new URL('../../resources/js/', import.meta.url).pathname;

await test('a backup check reads as passed, failed or not checked', () => {
    assert.equal(
        verifyLabel({ outcome: 'passed', method: null, message: null }),
        'Check passed',
    );
    assert.equal(
        verifyLabel({ outcome: 'failed', method: null, message: null }),
        'Check failed',
    );
    assert.equal(
        verifyLabel({ outcome: 'not_checked', method: null, message: null }),
        'Not checked',
    );
});

await test('a missing check has no label or tooltip, and a result shows method and message', () => {
    assert.equal(verifyTitle(null), undefined);
    assert.equal(verifyTitle(undefined), undefined);
    assert.equal(
        verifyTitle({ outcome: 'passed', method: null, message: null }),
        undefined,
    );
    assert.equal(
        verifyTitle({
            outcome: 'failed',
            method: 'pg_restore --list',
            message: 'Missing table.',
        }),
        'pg_restore --list: Missing table.',
    );
});

await test('backup lists draw the check only when the daemon sent one', () => {
    const sources = [
        ['components/backups/HistoryTable.vue', 'backup.verify'],
        ['components/machines/MachineBackupsTab.vue', 'backup.verify'],
        ['components/backups/BackupMachinesTable.vue', 'service.last.verify'],
    ];
    for (const [file, field] of sources) {
        const source = readFileSync(join(js, file), 'utf8');
        assert.match(source, new RegExp(`v-if="${field.replace('.', '\\.')}"`));
        assert.match(source, /verifyLabel\(/);
        assert.match(source, /verifyTitle\(/);
        assert.doesNotMatch(
            source,
            /verifyLabel\((?:backup|service\.last)\.verify \?\?/,
        );
    }
});
