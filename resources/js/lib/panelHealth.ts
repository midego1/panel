/**
 * Knowing when the panel itself is away, for the restarting screen.
 *
 * The panel can't tell which machine hosts it, so nothing here assumes one.
 * After a restart the page started, or a request that failed like the panel
 * was gone, the health route is asked every few seconds. Only
 * when it stops answering twice in a row is the panel called restarting, and
 * only when it answers twice in a row again is the page reloaded. Anything
 * that isn't a plain OK counts as still away: a refused connection, a timeout,
 * a 5xx from the panel's proxy, or the 52x pages a tunnel serves.
 */

/** The panel's health route (not Laravel's /up, which a workspace named "up" would answer), on whatever host the page is open on. */
export const HEALTH_PATH = '/health';
export const POLL_MS = 3_000;
export const TIMEOUT_MS = 4_000;
/** Answers in a row that mean the panel is back. */
export const BACK_AFTER = 2;
/** Misses in a row that mean the panel is away, not one request that failed. */
export const AWAY_AFTER = 2;
/** After this long a hint and a way to check again appear. Polling goes on. */
export const SLOW_AFTER_MS = 10 * 60_000;
/** How long a restart someone started is watched for, in case it comes late. */
export const WATCH_MS = 5 * 60_000;

/** The statuses a proxy or tunnel answers with while the panel behind it is away. */
export function isAwayStatus(status: number): boolean {
    return (
        status === 502 ||
        status === 503 ||
        status === 504 ||
        (status >= 520 && status <= 530)
    );
}

/**
 * The statuses only a proxy or tunnel in front of the panel sends, never the
 * panel itself (a 503 can be its own maintenance page). Their error pages are
 * kept off the screen, since the restarting screen replaces them.
 */
export function isProxyStatus(status: number): boolean {
    return status === 502 || status === 504 || (status >= 520 && status <= 530);
}

/** One ask of the health route: true only for a plain OK, within the timeout. */
export async function pingPanel(
    fetcher: typeof fetch = (...args) => fetch(...args),
    timeoutMs: number = TIMEOUT_MS,
    path: string = HEALTH_PATH,
): Promise<boolean> {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), timeoutMs);
    try {
        const response = await fetcher(path, {
            cache: 'no-store',
            credentials: 'omit',
            headers: { Accept: 'text/html' },
            signal: controller.signal,
        });

        return response.ok;
    } catch {
        return false;
    } finally {
        clearTimeout(timer);
    }
}

export type WatchPhase = 'idle' | 'watching' | 'away' | 'back';

export type WatchState = {
    phase: WatchPhase;
    /** When the panel was first found away, in ms. */
    since: number | null;
    /** Away for a long while: show the hint and the button. */
    slow: boolean;
    /** The last "Try again" found the panel still away. */
    retryFailed: boolean;
    /** A "Try again" is being answered. */
    checking: boolean;
};

export type PanelWatch = {
    /** A restart was started: watch for the panel going away for a while. */
    arm(): void;
    /** A request failed like the panel was away: find out. */
    suspect(): void;
    /** One round of asking. The driver calls it every POLL_MS while `active()`. */
    tick(): Promise<void>;
    /** The "Try again" button: ask now, and reload if the panel answers. */
    retry(): Promise<void>;
    active(): boolean;
    state(): WatchState;
};

type Options = {
    probe: () => Promise<boolean>;
    onRecovered: () => void;
    onChange?: (state: WatchState) => void;
    now?: () => number;
};

export function createPanelWatch({
    probe,
    onRecovered,
    onChange = () => {},
    now = Date.now,
}: Options): PanelWatch {
    let phase: WatchPhase = 'idle';
    let since: number | null = null;
    let watchUntil = 0;
    let misses = 0;
    let answers = 0;
    let retryFailed = false;
    let checking = false;
    let busy = false;

    function state(): WatchState {
        return {
            phase,
            since,
            slow:
                phase === 'away' &&
                since !== null &&
                now() - since >= SLOW_AFTER_MS,
            retryFailed,
            checking,
        };
    }

    function changed(): void {
        onChange(state());
    }

    function start(until: number): void {
        watchUntil = Math.max(watchUntil, until);
        if (phase === 'idle') {
            phase = 'watching';
            misses = 0;
            answers = 0;
            changed();
        }
    }

    function recovered(): void {
        phase = 'back';
        changed();
        onRecovered();
    }

    function record(answered: boolean): void {
        if (phase === 'watching') {
            if (answered) {
                misses = 0;
                if (now() >= watchUntil) {
                    phase = 'idle';
                    changed();
                }

                return;
            }
            if (++misses >= AWAY_AFTER) {
                phase = 'away';
                since = now();
                answers = 0;
                changed();
            }

            return;
        }

        if (phase === 'away') {
            answers = answered ? answers + 1 : 0;
            if (answers >= BACK_AFTER) {
                recovered();

                return;
            }
            changed();
        }
    }

    return {
        arm: () => start(now() + WATCH_MS),
        suspect: () => start(now()),
        async tick() {
            if (busy || (phase !== 'watching' && phase !== 'away')) return;
            busy = true;
            try {
                record(await probe());
            } finally {
                busy = false;
            }
        },
        async retry() {
            if (phase !== 'away' || checking) return;
            checking = true;
            retryFailed = false;
            changed();
            const answered = await probe();
            checking = false;
            if (answered && phase === 'away') {
                recovered();

                return;
            }
            retryFailed = !answered;
            changed();
        },
        active: () => phase === 'watching' || phase === 'away',
        state,
    };
}

/** How long the panel has been away, as 0:42 or 12:05 (or 1:02:03). */
export function formatElapsed(ms: number): string {
    const total = Math.max(0, Math.floor(ms / 1000));
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const seconds = String(total % 60).padStart(2, '0');

    return hours > 0
        ? `${hours}:${String(minutes).padStart(2, '0')}:${seconds}`
        : `${minutes}:${seconds}`;
}
