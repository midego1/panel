import { router } from '@inertiajs/vue3';
import type { Ref } from 'vue';
import { ref } from 'vue';
import { isNetworkError } from '@/lib/errors';
import {
    POLL_MS,
    createPanelWatch,
    isAwayStatus,
    isProxyStatus,
    pingPanel,
} from '@/lib/panelHealth';
import type { WatchState } from '@/lib/panelHealth';

const state = ref<WatchState>({
    phase: 'idle',
    since: null,
    slow: false,
    retryFailed: false,
    checking: false,
});

let timer: ReturnType<typeof setTimeout> | undefined;
let leaving = false;

const watch = createPanelWatch({
    probe: () => pingPanel(),
    onChange: (next) => (state.value = next),
    onRecovered: () => window.location.reload(),
});

function schedule(delay: number = POLL_MS): void {
    if (!watch.active() || timer !== undefined) return;
    timer = setTimeout(() => {
        timer = undefined;
        void watch.tick().then(() => schedule());
    }, delay);
}

/** A restart was started from this page: if the panel goes away with it, say so. */
export function watchForRestart(): void {
    watch.arm();
    schedule();
}

/** A request failed like the panel was away. Not a restart until the panel stops answering. */
function suspectRestart(): void {
    if (leaving || navigator.onLine === false) return;
    watch.suspect();
    // Ask soon: the screen shouldn't wait on the usual pace to find the panel away.
    schedule(300);
}

let installed = false;

/** Listens for the page's own requests failing, once. */
export function initializePanelRestart(): void {
    if (installed) return;
    installed = true;
    window.addEventListener('pagehide', () => (leaving = true));
    window.addEventListener('pageshow', () => (leaving = false));
    router.on('networkError', (event) => {
        if (isNetworkError(event.detail.error)) suspectRestart();
    });
    router.on('httpException', (event) => {
        const { status } = event.detail.response;
        if (!isAwayStatus(status)) return;
        suspectRestart();

        // A proxy's error page for a panel that's away would open in Inertia's
        // error dialog. The restarting screen takes its place, so it stays shut.
        return isProxyStatus(status) ? false : undefined;
    });
}

export function usePanelRestart(): {
    state: Readonly<Ref<WatchState>>;
    retry: () => Promise<void>;
} {
    return { state, retry: () => watch.retry() };
}
