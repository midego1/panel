export type CodeCopyLabels = { copy: string; copied: string };

// Lucide's Copy and Check, the icons of the "Copy answer" action under an answer.
const COPY_ICON =
    '<svg class="mi-copy" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></svg>';
const DONE_ICON =
    '<svg class="mi-pop" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>';

function escapeAttribute(value: string): string {
    return value
        .replace(/&/g, '&amp;')
        .replace(/"/g, '&quot;')
        .replace(/</g, '&lt;');
}

/**
 * Puts a copy button under every code block of already sanitised answer HTML.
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
            `<div class="code-block"><pre>${code}</pre><button type="button" class="code-copy" data-code-copy="${escapeAttribute(`${scope}:${n++}`)}" aria-label="${label}" title="${label}">${COPY_ICON}</button></div>`,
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
    button.innerHTML = copied ? DONE_ICON : COPY_ICON;
}

/** The block's text as written: no markup, and without the newline that ends a fence. */
export function rawCode(text: string): string {
    return text.replace(/\r?\n$/, '');
}
