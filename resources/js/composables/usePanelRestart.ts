import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import type { Ref } from 'vue';
import { ref } from 'vue';
import { isNetworkError } from '@/lib/errors';
import {
    createKeptError,
    createPanelWatch,
    hidesErrorPage,
    isAwayStatus,
    pingPanel,
    reloadDelay,
    replyMayBeLost,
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
// Whether the listeners are on. They are only while a page with the restarting
// screen is mounted and the edition shows it: public status pages and embeds
// have no screen, so they ask nothing and keep Inertia's error dialog. Until
// then watchForRestart() and suspectRestart() do nothing.
let installed = false;
let users = 0;
let removeListeners: (() => void) | undefined;
// An error page kept from opening on the guess that the panel is away.
const keptError = createKeptError(() =>
    toast.error(
        trans('Couldn’t reach the panel. Check your connection and try again.'),
        { id: 'network' },
    ),
);

const watch = createPanelWatch({
    probe: () => pingPanel(),
    offline: () => navigator.onLine === false,
    onChange: (next) => {
        state.value = next;
        keptError.phase(next.phase);
    },
    // The panel answers, so it never went away: the error that was kept back
    // still has to be said, now and not when the watch ends.
    onProbe: (answered) => keptError.answered(answered),
    // Pages that waited out the same restart don't all reload in the same
    // moment, which would hit the panel as it comes back. Someone who pressed
    // "Try again" is not made to wait.
    onRecovered: (manual) =>
        setTimeout(() => window.location.reload(), manual ? 0 : reloadDelay()),
});

// Without delay: the watch says, and waits longer the longer the panel is away.
function schedule(delay?: number): void {
    if (!installed || !watch.active() || timer !== undefined) return;
    timer = setTimeout(() => {
        timer = undefined;
        void watch.tick().then(() => schedule());
    }, delay ?? watch.nextDelay());
}

/** A restart was started from this page: if the panel goes away with it, say so. */
export function watchForRestart(): void {
    if (!installed) return;
    watch.arm();
    schedule();
}

/**
 * A request failed like the panel was away (no answer, or a proxy's 502, 503,
 * 504 or 52x). Not a restart until the health route stops answering too, and
 * for a while.
 */
export function suspectRestart(): void {
    if (!installed || leaving || navigator.onLine === false) return;
    watch.suspect();
    // Ask soon: the screen shouldn't wait on the usual pace to find the panel away.
    schedule(300);
}

/**
 * The reply to a restart request may not have come, because the restart took
 * the panel with it. Not a restart until the health route stops answering too:
 * a real error reply (a 4xx, a 500) does nothing here. `status` is the reply's
 * HTTP status, or null when nothing came back.
 */
export function suspectLostReply(status: number | null): void {
    if (replyMayBeLost(status)) suspectRestart();
}

function listen(): () => void {
    const pagehide = (): void => {
        leaving = true;
    };
    const pageshow = (): void => {
        leaving = false;
    };
    // No network here is no news about the panel: drop what was counted, and
    // ask again a moment after it's back.
    const offline = (): void => {
        clearTimeout(timer);
        timer = undefined;
        watch.reset();
    };
    const online = (): void => {
        watch.reset();
        schedule(1_000);
    };
    window.addEventListener('pagehide', pagehide);
    window.addEventListener('pageshow', pageshow);
    window.addEventListener('offline', offline);
    window.addEventListener('online', online);
    const offNetwork = router.on('networkError', (event) => {
        if (isNetworkError(event.detail.error)) suspectRestart();
    });
    const offHttp = router.on('httpException', (event) => {
        const { status } = event.detail.response;
        if (!isAwayStatus(status)) return;
        suspectRestart();
        if (!hidesErrorPage(status) || !watch.active()) return;

        // A proxy's error page for a panel that's away would open in Inertia's
        // error dialog. The restarting screen takes its place, so it stays shut.
        keptError.keep();

        return false;
    });

    return () => {
        window.removeEventListener('pagehide', pagehide);
        window.removeEventListener('pageshow', pageshow);
        window.removeEventListener('offline', offline);
        window.removeEventListener('online', online);
        offNetwork();
        offHttp();
    };
}

/**
 * Turns the listeners on, for a page that has the restarting screen and runs on
 * an edition that shows it. Call the function it returns when that page goes
 * away; the listeners come off with the last one.
 */
export function installPanelRestart(): () => void {
    users++;
    if (users === 1) {
        installed = true;
        removeListeners = listen();
    }
    let done = false;

    return () => {
        if (done) return;
        done = true;
        users--;
        if (users > 0) return;
        installed = false;
        removeListeners?.();
        removeListeners = undefined;
        clearTimeout(timer);
        timer = undefined;
        watch.stop();
    };
}

export function usePanelRestart(): {
    state: Readonly<Ref<WatchState>>;
    retry: () => Promise<void>;
} {
    return { state, retry: () => watch.retry() };
}
