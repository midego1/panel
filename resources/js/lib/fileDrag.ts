// Drags that carry files from the desktop, and who they belong to: the page deploys what is
// dropped on it, the Ask AI panel attaches it. The panel marks itself with ASSISTANT_DROP.

export const ASSISTANT_DROP = 'data-assistant-drop';

// The column Ask AI sits in: the sidebar, with its gap to the page, or the mobile sheet.
const ASSISTANT_COLUMN = '#assistant-panel, [data-assistant-sheet]';

type DragHandlers = Record<
    'onDragenter' | 'onDragover' | 'onDragleave' | 'onDrop',
    (event: DragEvent) => void
>;

// Puts the drag handlers on `target`; the returned function takes every one off again.
function listenForDrags(
    target: EventTarget,
    handlers: DragHandlers,
): () => void {
    const listeners: [string, (event: DragEvent) => void][] = [
        ['dragenter', handlers.onDragenter],
        ['dragover', handlers.onDragover],
        ['dragleave', handlers.onDragleave],
        ['drop', handlers.onDrop],
    ];
    for (const [type, listener] of listeners)
        target.addEventListener(type, listener as EventListener);

    return () => {
        for (const [type, listener] of listeners)
            target.removeEventListener(type, listener as EventListener);
    };
}

// Makes the whole column around the Ask AI panel its drop zone, so a drop in the gap beside the
// panel attaches too instead of falling through to deploy. `listen` is the zone's own.
export function listenForAssistantDrops(
    panel: Element,
    listen: (target: EventTarget) => () => void,
): () => void {
    const column = panel.closest(ASSISTANT_COLUMN) ?? panel;
    column.setAttribute(ASSISTANT_DROP, '');
    const stop = listen(column);

    return () => {
        stop();
        column.removeAttribute(ASSISTANT_DROP);
    };
}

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

export type FileDropState = { over: boolean; refused: boolean };

// The drag handling of a drop zone for files, without a framework: `over` is true while a drag with
// files is above the zone, however many children it crosses. `refused` is true while the drag holds
// only files the zone can't take (when `imagesOnly`); the drop still reaches `onFiles`, which says
// why nothing was attached. `onChange` hears
// every change of the two, so a component can mirror them in refs.
export function createFileDropZone(
    onFiles: (files: File[]) => void,
    options: { imagesOnly?: boolean } = {},
    onChange: (state: FileDropState) => void = () => {},
) {
    const depth = dragDepth();
    const state: FileDropState = { over: false, refused: false };

    function set(over: boolean, refused: boolean): void {
        state.over = over;
        state.refused = refused;
        onChange({ over, refused });
    }

    function onDragenter(event: DragEvent): void {
        if (!carriesFiles(event.dataTransfer?.types)) return;
        event.preventDefault();
        depth.enter();
        set(
            true,
            !!options.imagesOnly && onlyNonImages(event.dataTransfer?.items),
        );
    }

    function onDragover(event: DragEvent): void {
        if (!carriesFiles(event.dataTransfer?.types)) return;
        event.preventDefault();
        if (event.dataTransfer)
            event.dataTransfer.dropEffect = state.refused ? 'none' : 'copy';
        set(true, state.refused);
    }

    function onDragleave(event: DragEvent): void {
        if (!carriesFiles(event.dataTransfer?.types)) return;
        const over = depth.leave();
        set(over, over && state.refused);
    }

    function onDrop(event: DragEvent): void {
        depth.reset();
        set(false, false);
        if (!carriesFiles(event.dataTransfer?.types)) return;
        event.preventDefault();
        onFiles(Array.from(event.dataTransfer?.files ?? []));
    }

    function listen(target: EventTarget): () => void {
        return listenForDrags(target, {
            onDragenter,
            onDragover,
            onDragleave,
            onDrop,
        });
    }

    return {
        get over(): boolean {
            return state.over;
        },
        get refused(): boolean {
            return state.refused;
        },
        onDragenter,
        onDragover,
        onDragleave,
        onDrop,
        listen,
    };
}

type DeployDropOptions = {
    canManage: () => boolean;
    // Another dialog (like Deploy service, which takes drops itself) keeps its own drops.
    dialogOpen: () => boolean;
    // The overlay shows while this is true.
    onChange: (dragging: boolean) => void;
    // The page was dropped on: read the files now, the browser only lets a drop handler do that.
    onDrop: (data: DataTransfer | null) => void;
};

// The page-wide "Drop to deploy" drag, on the window. The Ask AI panel takes its own drops (as
// attachments), so nothing here acts on a drag inside it: its enters and leaves are skipped as a
// pair, and one that slips through (the drag started over the panel, say) ends the overlay
// instead of leaving it up.
export function createDeployDrop(options: DeployDropOptions) {
    const depth = dragDepth();
    let dragging = false;

    function set(value: boolean): void {
        if (dragging === value) return;
        dragging = value;
        options.onChange(value);
    }

    function leaveForAssistant(event: DragEvent): boolean {
        if (!overAssistant(event.target)) return false;
        depth.reset();
        set(false);

        return true;
    }

    function onEnter(event: DragEvent): void {
        if (!options.canManage() || !carriesFiles(event.dataTransfer?.types))
            return;
        if (leaveForAssistant(event)) return;
        if (!dragging && options.dialogOpen()) return;
        depth.enter();
        set(true);
    }

    function onOver(event: DragEvent): void {
        if (!dragging) return;
        if (leaveForAssistant(event)) return;
        event.preventDefault();
        if (event.dataTransfer) event.dataTransfer.dropEffect = 'copy';
    }

    function onLeave(event: DragEvent): void {
        if (!dragging || overAssistant(event.target)) return;
        if (!depth.leave()) set(false);
    }

    function onDrop(event: DragEvent): void {
        if (!dragging) return;
        depth.reset();
        set(false);
        if (event.defaultPrevented || overAssistant(event.target)) return;
        event.preventDefault();
        options.onDrop(event.dataTransfer);
    }

    // Listens on the window; the returned function takes every listener off again.
    function listen(target: EventTarget): () => void {
        return listenForDrags(target, {
            onDragenter: onEnter,
            onDragover: onOver,
            onDragleave: onLeave,
            onDrop,
        });
    }

    return { onEnter, onOver, onLeave, onDrop, listen };
}
