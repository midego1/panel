import { router } from '@inertiajs/vue3';
import type { Appearance } from '@/types';

/** The mode saved on the signed-in person's account, if they've picked one there. */
export function savedAppearance(
    props: Record<string, unknown>,
): Appearance | null {
    const saved = (
        props.auth as { user?: { appearance?: unknown } } | undefined
    )?.user?.appearance;

    return saved === 'light' || saved === 'dark' || saved === 'system'
        ? saved
        : null;
}

/** Whose account the page shows, and how many times its mode had been saved then. */
function savedVersion(props: Record<string, unknown>): {
    user: unknown;
    version: number;
} {
    const user = (
        props.auth as
            | { user?: { id?: unknown; appearance_version?: unknown } | null }
            | undefined
    )?.user;
    const version = user?.appearance_version;

    return {
        user: user?.id ?? null,
        version: typeof version === 'number' ? version : 0,
    };
}

/**
 * Calls apply with the mode saved on the account whenever a page brings one this
 * browser isn't using: on load, on every visit, and on partial reloads such as the
 * one Ask AI makes after set_appearance_mode.
 */
export function followSavedAppearance(
    initial: Record<string, unknown>,
    current: () => Appearance | null,
    apply: (mode: Appearance) => void,
): void {
    // The newest save seen for each account, with the mode it saved, so a page from
    // history or the prefetch cache can't bring an older mode back, and going back
    // to an account from an older page restores that account's own newest mode.
    const newest = new Map<
        unknown,
        { version: number; mode: Appearance | null }
    >();

    const sync = (props: Record<string, unknown>) => {
        // Staff viewing as someone keep their own browser's mode, not the person's.
        if (props.viewingAs) {
            return;
        }

        // The version counts saves, so it tells them apart even within one second.
        const seen = savedVersion(props);

        if (seen.user === null) {
            return;
        }

        const known = newest.get(seen.user);
        let saved: Appearance | null;

        if (known && seen.version < known.version) {
            saved = known.mode;
        } else {
            saved = savedAppearance(props);
            newest.set(seen.user, { version: seen.version, mode: saved });
        }

        if (saved && saved !== current()) {
            apply(saved);
        }
    };

    sync(initial);
    router.on('navigate', (event) => sync(event.detail.page.props));
    router.on('success', (event) => sync(event.detail.page.props));
}
