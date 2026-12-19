// Drags that carry files from the desktop, and who they belong to: the page deploys what is
// dropped on it, the Ask AI panel attaches it. The panel marks itself with ASSISTANT_DROP.

export const ASSISTANT_DROP = 'data-assistant-drop';

export function carriesFiles(
    types: Iterable<string> | null | undefined,
): boolean {
    return Array.from(types ?? []).includes('Files');
}

type DragItem = { kind: string; type: string };

// Is every file in this drag known not to be an image? Browsers tell a file's type while it
// is still being dragged, but not always (a folder has none). An unknown type counts as maybe an image.
export function onlyNonImages(
    items: ArrayLike<DragItem> | null | undefined,
): boolean {
    const files = Array.from(items ?? []).filter(
        (item) => item.kind === 'file',
    );

    return (
        files.length > 0 &&
        files.every(
            (item) => item.type !== '' && !item.type.startsWith('image/'),
        )
    );
}

type Closest = { closest?: (selector: string) => unknown };

// Is this drag event inside the Ask AI panel (the sidebar or its mobile sheet)?
export function overAssistant(target: EventTarget | Closest | null): boolean {
    const element = target as Closest | null;

    return typeof element?.closest === 'function'
        ? element.closest(`[${ASSISTANT_DROP}]`) !== null
        : false;
}

// dragenter and dragleave fire for every element the pointer crosses, and the enter of the next
// element comes before the leave of the last one. So a drag is over a zone while enters outnumber leaves.
export function dragDepth() {
    let depth = 0;

    return {
        enter(): void {
            depth++;
        },
        // Returns whether the drag is still over the zone.
        leave(): boolean {
            depth = Math.max(0, depth - 1);

            return depth > 0;
        },
        reset(): void {
            depth = 0;
        },
        get active(): boolean {
            return depth > 0;
        },
    };
}

// How far in from the right edge of the window the deploy overlay stops, so it leaves the open Ask AI
// panel alone. A closed (inert) or collapsed panel leaves it covering the whole page.
export function overlayInset(
    panel: { left: number; width: number; inert: boolean } | null,
    viewportWidth: number,
): number {
    if (!panel || panel.inert || panel.width <= 0) return 0;

    return Math.max(0, Math.round(viewportWidth - panel.left));
}
