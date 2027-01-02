export type IntegrationPanelState = {
    managesServers: boolean;
    openBaoPaths?: unknown;
    regions?: unknown;
    cloudflare?: unknown;
    projects?: unknown;
    tailscale?: unknown;
    netbird?: unknown;
    dockerHub?: unknown;
    account?: unknown;
    routing?: unknown;
    events?: unknown;
    linkedApps?: unknown;
    incidents?: readonly unknown[] | null;
    operations: readonly unknown[];
};

/**
 * Whether the account page has a panel of the provider's own in its main
 * column. Deferred props are undefined until they load, so anything that is
 * not explicitly null counts as a panel that is on its way.
 */
export function hasProviderPanels(state: IntegrationPanelState): boolean {
    return (
        state.managesServers ||
        state.openBaoPaths !== null ||
        state.regions !== null ||
        state.cloudflare !== null ||
        state.projects !== null ||
        state.tailscale !== null ||
        state.netbird !== null ||
        state.dockerHub !== null ||
        state.account !== null ||
        state.routing !== null ||
        state.events !== null ||
        state.linkedApps !== null ||
        (state.incidents?.length ?? 0) > 0 ||
        state.operations.length > 0
    );
}
