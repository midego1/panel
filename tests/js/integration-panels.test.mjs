import assert from 'node:assert/strict';
import test from 'node:test';
import { hasProviderPanels } from '../../resources/js/components/integrations/panels.ts';

const empty = {
    managesServers: false,
    openBaoPaths: null,
    regions: null,
    cloudflare: null,
    projects: null,
    tailscale: null,
    netbird: null,
    dockerHub: null,
    account: null,
    routing: null,
    events: null,
    linkedApps: null,
    incidents: null,
    operations: [],
};

await test('a provider with no panels of its own has an empty main column', () => {
    assert.equal(hasProviderPanels(empty), false);
    assert.equal(hasProviderPanels({ ...empty, incidents: [] }), false);
});

await test('OpenBao allowed paths and provider panels fill the main column', () => {
    assert.equal(
        hasProviderPanels({
            ...empty,
            openBaoPaths: { paths: [], stale: [], mount: 'secret', kv: 2 },
        }),
        true,
    );
    assert.equal(hasProviderPanels({ ...empty, managesServers: true }), true);
    assert.equal(hasProviderPanels({ ...empty, projects: [] }), true);
    assert.equal(hasProviderPanels({ ...empty, events: [] }), true);
    assert.equal(hasProviderPanels({ ...empty, linkedApps: [] }), true);
    assert.equal(hasProviderPanels({ ...empty, incidents: [{ id: 1 }] }), true);
    assert.equal(
        hasProviderPanels({ ...empty, operations: [{ id: 1 }] }),
        true,
    );
});

await test('deferred panels count while they load', () => {
    assert.equal(hasProviderPanels({ ...empty, account: undefined }), true);
    assert.equal(hasProviderPanels({ ...empty, cloudflare: undefined }), true);
});
