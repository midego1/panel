import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import type { Ref } from 'vue';
import { ref } from 'vue';
import { isNetworkError } from '@/lib/errors';
import {
    POLL_MS,
    createPanelWatch,
    hidesErrorPage,
    isAwayStatus,
    pingPanel,
} from '@/lib/panelHealth';
import type { WatchState } from '@/lib/panelHealth';
import { toast } from '@/lib/toast';

const state = ref<WatchState>({
    phase: 'idle',
    since: null,
    slow: false,
    retryFailed: false,
    checking: false,
});

let timer: ReturnType<typeof setTimeout> | undefined;
let leaving = false;
// An error page was kept from opening on the guess that the panel is away.
let hidden = false;

const watch = createPanelWatch({
    probe: () => pingPanel(),
    offline: () => navigator.onLine === false,
    onChange: (next) => {
        const before = state.value.phase;
        state.value = next;
        // The panel never went away after all: the error that was kept back
        // still has to be said.
        if (hidden && next.phase === 'idle' && before === 'watching') {
            toast.error(
                trans(
                    'Couldn’t reach the panel. Check your connection and try again.',
                ),
                { id: 'network' },
            );
        }
        if (next.phase !== 'watching') hidden = false;
    },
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

/**
 * A request failed like the panel was away (no answer, or a proxy's 502, 503,
 * 504 or 52x). Not a restart until the health route stops answering too, and
 * for a while.
 */
export function suspectRestart(): void {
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
    // No network here is no news about the panel: drop what was counted, and
    // ask again a moment after it's back.
    window.addEventListener('offline', () => {
        clearTimeout(timer);
        timer = undefined;
        watch.reset();
    });
    window.addEventListener('online', () => {
        watch.reset();
        schedule(1_000);
    });
    router.on('networkError', (event) => {
        if (isNetworkError(event.detail.error)) suspectRestart();
    });
    router.on('httpException', (event) => {
        const { status } = event.detail.response;
        if (!isAwayStatus(status)) return;
        suspectRestart();
        if (!hidesErrorPage(status) || !watch.active()) return;

        // A proxy's error page for a panel that's away would open in Inertia's
        // error dialog. The restarting screen takes its place, so it stays shut.
        hidden = true;

        return false;
    });
}

export function usePanelRestart(): {
    state: Readonly<Ref<WatchState>>;
    retry: () => Promise<void>;
} {
    return { state, retry: () => watch.retry() };
}
