import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import test from 'node:test';
import {
    backupVerifyBadge,
    verifyLabel,
    verifyMessage,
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

await test('a missing check has no title, and a result reads its label, method and message', () => {
    assert.equal(verifyTitle(null), undefined);
    assert.equal(verifyTitle(undefined), undefined);
    assert.equal(
        verifyTitle({ outcome: 'passed', method: null, message: null }),
        'Check passed',
    );
    assert.equal(
        verifyTitle({ outcome: 'not_checked', method: null, message: null }),
        'Not checked',
    );
    assert.equal(
        verifyTitle({
            outcome: 'failed',
            method: 'pg_restore --list',
            message: 'Missing table.',
        }),
        'Check failed: pg_restore --list: Missing table.',
    );
});

await test('a failed check takes over the badge, and passed or unchecked shows a marker', () => {
    const failed = backupVerifyBadge('succeeded', {
        outcome: 'failed',
        method: 'pg_restore --list',
        message: 'Missing table.',
    });
    assert.equal(failed?.kind, 'failed');
    assert.equal(failed?.label, 'Check failed');
    assert.equal(
        failed?.title,
        'Check failed: pg_restore --list: Missing table.',
    );

    const passed = backupVerifyBadge('succeeded', {
        outcome: 'passed',
        method: null,
        message: null,
    });
    assert.equal(passed?.kind, 'passed');
    assert.equal(passed?.label, 'Check passed');

    const unchecked = backupVerifyBadge('succeeded', {
        outcome: 'not_checked',
        method: null,
        message: null,
    });
    assert.equal(unchecked?.kind, 'not_checked');
    assert.equal(unchecked?.label, 'Not checked');

    assert.equal(backupVerifyBadge('succeeded', null), null);
    assert.equal(
        backupVerifyBadge('failed', {
            outcome: 'failed',
            method: null,
            message: null,
        }),
        null,
    );
});

await test('only a failed check sends its message to the error spot', () => {
    assert.equal(
        verifyMessage('succeeded', {
            outcome: 'failed',
            method: null,
            message: 'Missing table.',
        }),
        'Missing table.',
    );
    assert.equal(
        verifyMessage('succeeded', {
            outcome: 'passed',
            method: null,
            message: 'All tables.',
        }),
        null,
    );
    assert.equal(
        verifyMessage('failed', {
            outcome: 'failed',
            method: null,
            message: 'Missing table.',
        }),
        null,
    );
});

await test('backup lists share the check badge logic and marker component', () => {
    const component = readFileSync(
        join(js, 'components/backups/BackupVerifyMark.vue'),
        'utf8',
    );
    assert.match(component, /backupVerifyBadge\(/);
    assert.match(component, /check\.kind !== 'failed'/);
    assert.match(component, /role="img"/);
    assert.match(component, /:aria-label="mark\.title"/);
    assert.match(component, /:title="mark\.title"/);
    assert.match(component, /CircleCheck/);
    assert.match(component, /CircleMinus/);

    const sources = [
        'components/backups/HistoryTable.vue',
        'components/machines/MachineBackupsTab.vue',
        'components/backups/BackupMachinesTable.vue',
    ];
    for (const file of sources) {
        const source = readFileSync(join(js, file), 'utf8');
        assert.match(source, /backupVerifyBadge\(/);
        assert.doesNotMatch(source, /\.verify\??\.outcome/);
        assert.doesNotMatch(source, /role="img"/);
        const tag = source.match(/<BackupVerifyMark[\s\S]*?\/>/)?.[0] ?? '';
        assert.match(tag, /:state=/);
        assert.match(tag, /:verify=/);
    }
});
