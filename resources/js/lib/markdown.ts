import DOMPurify from 'dompurify';
import { marked } from 'marked';

function allowed(href: string): boolean {
    try {
        const url = new URL(href, window.location.href);
        if (url.protocol === 'mailto:') return true;

        const site = window.location.hostname.split('.').slice(-2).join('.');
        return (
            url.protocol === 'https:' &&
            [site, `docs.${site}`, `status.${site}`].includes(url.hostname)
        );
    } catch {
        return false;
    }
}

// No DOM under SSR: DOMPurify can't sanitise there, so renderMarkdown returns ''.
if (DOMPurify.isSupported)
    DOMPurify.addHook('afterSanitizeAttributes', (node) => {
        if (node.tagName !== 'A') return;

        if (!allowed(node.getAttribute('href') ?? '')) {
            node.removeAttribute('href');
            return;
        }
        const href = node.getAttribute('href') ?? '';
        const url = new URL(href, window.location.href);
        if (node.textContent === href && url.protocol === 'https:') {
            node.textContent = (url.host + url.pathname).replace(/\/$/, '');
        }
        if (
            url.host === window.location.host &&
            url.pathname === '/register' &&
            !url.searchParams.has('utm_source') &&
            !window.location.hostname.startsWith('docs.')
        ) {
            url.searchParams.set('utm_source', 'ask-serveros');
            url.searchParams.set('utm_medium', 'chat');
            node.setAttribute('href', url.toString());
        }
        if (url.host !== window.location.host) {
            node.setAttribute('target', '_blank');
            node.setAttribute('rel', 'noopener');
        }
    });

/**
 * No en or em dashes in what a person reads. Code blocks are left as written,
 * so what the copy button copies is what the model wrote.
 */
export function plainDashes(html: string): string {
    return html.replace(
        /<pre>[\s\S]*?<\/pre>|( *[\u2013\u2014] +)|[\u2013\u2014]/g,
        (match, spaced) =>
            match.startsWith('<pre>') ? match : spaced ? ', ' : '-',
    );
}

// No images or media: fetching a URL from an answer could leak what the model read.
const FORBID_TAGS = [
    'img',
    'picture',
    'source',
    'video',
    'audio',
    'track',
    'svg',
    'math',
    'iframe',
    'object',
    'embed',
    'form',
    'input',
    'button',
    'style',
];

function markdownHtml(markdown: string): string {
    return plainDashes(
        marked.parse(markdown, { gfm: true, breaks: true, async: false }),
    );
}

/**
 * Untrusted text (an agent's summary of what it saw on a machine) also loses
 * class and id, so its HTML can't borrow the page's own styles to draw a
 * fake screen over it.
 */
export function renderMarkdown(markdown: string, untrusted = false): string {
    if (!DOMPurify.isSupported) return '';

    return DOMPurify.sanitize(markdownHtml(markdown), {
        FORBID_TAGS,
        FORBID_ATTR: [
            'style',
            'srcset',
            'background',
            'poster',
            ...(untrusted ? ['class', 'id', 'name'] : []),
        ],
    });
}

/**
 * The same as renderMarkdown, as DOM nodes to insert as they are. Nothing
 * turns them back into an HTML string, so no string edit can come after
 * DOMPurify.
 */
export function renderMarkdownNodes(markdown: string): DocumentFragment {
    const nodes = DOMPurify.isSupported
        ? DOMPurify.sanitize(markdownHtml(markdown), {
              FORBID_TAGS,
              FORBID_ATTR: ['style', 'srcset', 'background', 'poster'],
              RETURN_DOM_FRAGMENT: true,
          })
        : null;

    return nodes ?? document.createDocumentFragment();
}
