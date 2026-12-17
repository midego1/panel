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
    const sync = (props: Record<string, unknown>) => {
        const saved = savedAppearance(props);

        if (saved && saved !== current()) {
            apply(saved);
        }
    };

    sync(initial);
    router.on('navigate', (event) => sync(event.detail.page.props));
    router.on('success', (event) => sync(event.detail.page.props));
}
