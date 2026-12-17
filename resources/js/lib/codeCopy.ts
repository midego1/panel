export type CodeCopyLabels = { copy: string; copied: string };

const COPY_ICON =
    '<svg class="code-copy-icon" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="14" height="14" x="8" y="8" rx="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></svg>';
const DONE_ICON =
    '<svg class="code-copy-icon" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>';

function escapeAttribute(value: string): string {
    return value
        .replace(/&/g, '&amp;')
        .replace(/"/g, '&quot;')
        .replace(/</g, '&lt;');
}

/**
 * Puts a copy button on every code block of already sanitised answer HTML.
 * The buttons are made here, after DOMPurify, so they are ours and not the
 * model's. `scope` keeps ids unique between answers; `copied` is the id of the
 * block that was just copied, so a block that re-renders while the answer
 * streams keeps its state.
 */
export function addCopyButtons(
    html: string,
    scope: string,
    copied: string | null,
    labels: CodeCopyLabels,
): string {
    let n = 0;

    return html
        .replace(/<pre>/g, () => {
            const id = `${scope}:${n++}`;
            const done = id === copied;
            const label = escapeAttribute(done ? labels.copied : labels.copy);

            return `<div class="code-block"><button type="button" class="code-copy" data-code-copy="${escapeAttribute(id)}"${done ? ' data-copied' : ''} aria-label="${label}" title="${label}">${done ? DONE_ICON : COPY_ICON}</button><pre>`;
        })
        .replace(/<\/pre>/g, '</pre></div>');
}

/** The block's text as written: no markup, and without the newline that ends a fence. */
export function rawCode(text: string): string {
    return text.replace(/\r?\n$/, '');
}
