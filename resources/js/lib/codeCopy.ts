/** `icon` is the inner SVG of the copy icon (24px viewBox), as lib/solarIcons.ts exports it. */
export type CodeCopyLabels = { copy: string; copied: string; icon: string };

function copyIcon(body: string): string {
    return `<svg class="code-copy-icon" viewBox="0 0 24 24" width="14" height="14" aria-hidden="true">${body}</svg>`;
}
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
 * model's. `scope` keeps ids unique between answers.
 */
export function addCopyButtons(
    html: string,
    scope: string,
    labels: CodeCopyLabels,
): string {
    let n = 0;
    const label = escapeAttribute(labels.copy);

    return html.replace(
        /<pre>([\s\S]*?)<\/pre>/g,
        (_, code: string) =>
            `<div class="code-block"><button type="button" class="code-copy" data-code-copy="${escapeAttribute(`${scope}:${n++}`)}" aria-label="${label}" title="${label}">${copyIcon(labels.icon)}</button><pre>${code}</pre></div>`,
    );
}

/**
 * Shows or clears the copied state on a button in place. The answer's HTML is
 * not rendered again, so the button keeps its keyboard focus.
 */
export function showCopied(
    button: Element,
    copied: boolean,
    labels: CodeCopyLabels,
): void {
    const label = copied ? labels.copied : labels.copy;

    if (copied) button.setAttribute('data-copied', '');
    else button.removeAttribute('data-copied');
    button.setAttribute('aria-label', label);
    button.setAttribute('title', label);
    button.innerHTML = copied ? DONE_ICON : copyIcon(labels.icon);
}

/** The block's text as written: no markup, and without the newline that ends a fence. */
export function rawCode(text: string): string {
    return text.replace(/\r?\n$/, '');
}
