/**
 * Comment bodies: stored HTML → what the thread and the editor show.
 *
 * Comments written in the rich-text composer start with a <p>, <ul> or <ol>.
 * Older ones are plain text with raw newlines that the server already
 * entity-encoded (R&amp;D), so they get wrapped, never escaped again.
 *
 * A mention picked from the list is stored as
 *     <span data-type="mention" data-id="12">@Name</span>
 * and a typed one ("@lucia") stays plain text. Either way it is highlighted
 * only when that person is in comment.mentions — a highlight means they were
 * notified. (Authors mentioning themselves are the one exception.)
 *
 * Colored text is <span data-color="red"> or "blue": see textColor.js.
 */

import DOMPurify from 'dompurify';

const SANITIZE = {
    ALLOWED_TAGS: ['p', 'br', 'strong', 'em', 'b', 'i', 'a', 'ul', 'ol', 'li', 'span', 'code', 'pre', 'blockquote'],
    ALLOWED_ATTR: ['href', 'title', 'start', 'data-type', 'data-id', 'data-color'],
    ALLOW_DATA_ATTR: false,
    RETURN_DOM_FRAGMENT: true,
};

function toHtml(body) {
    const text = String(body ?? '').trim();
    if (!text || /^<(p|ul|ol)\b/i.test(text)) return text;
    return text
        .split(/\n\s*\n/)
        .map(block => `<p>${block.replace(/\n/g, '<br>')}</p>`)
        .join('');
}

const nameKey = (name) => String(name || '').trim().replace(/\s+/g, ' ').toLowerCase();

/**
 * Names that may follow a typed "@", mapped to the person to highlight.
 * Everyone's full name is included, even people who weren't notified, so that
 * "@Reyes, Carlos R" is never mistaken for a different Reyes. Those — and names
 * two people share — map to null: recognised, not highlighted.
 */
function typedNames(people, notified) {
    const names = new Map();
    const add = (name, person) => {
        const key = nameKey(name);
        if (key) names.set(key, names.has(key) && names.get(key) !== person ? null : person);
    };
    for (const person of people) {
        if (!notified.has(person.id)) {
            add(person.display_name, null);
            continue;
        }
        const { display_name, user_login, first_name, last_name } = person;
        [display_name, user_login, first_name, last_name].forEach(name => add(name, person));
        if (first_name && last_name) {
            add(`${first_name} ${last_name}`, person);
            add(`${last_name} ${first_name}`, person);
        }
    }
    return names;
}

function highlightTypedNames(root, people, notified) {
    const names = typedNames(people, notified);
    if (!names.size) return;

    // Longest first, so "@Reyes, Lucia A" wins over "@Reyes".
    const alternatives = [...names.keys()]
        .sort((a, b) => b.length - a.length)
        .map(name => name.replace(/[\\^$.*+?()[\]{}|]/g, '\\$&').replace(/ /g, '\\s+'))
        .join('|');
    const pattern = new RegExp(`(^|[^\\p{L}\\p{N}_@])(@(${alternatives}))(?![\\p{L}\\p{N}_])`, 'giu');

    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    const textNodes = [];
    while (walker.nextNode()) {
        if (!walker.currentNode.parentElement.closest('a, [data-type]')) textNodes.push(walker.currentNode);
    }

    for (const node of textNodes) {
        const text = node.data;
        const parts = [];
        let done = 0;
        for (const match of text.matchAll(pattern)) {
            const person = names.get(nameKey(match[3]));
            if (!person) continue;
            const start = match.index + match[1].length;
            const span = document.createElement('span');
            span.dataset.type = 'mention';
            span.dataset.id = person.id;
            span.textContent = match[2];
            parts.push(text.slice(done, start), span);
            done = start + match[2].length;
        }
        if (parts.length) node.replaceWith(...parts, text.slice(done));
    }
}

/**
 * Safe HTML for v-html, and for loading a comment back into the editor.
 *
 * @param {object} comment A comment from the API (body, mentions, user_id).
 * @param {object[]} people Everyone the thread can name: {id, display_name, …}.
 */
export function renderCommentBody(comment, people = []) {
    const notified = new Set([...(comment.mentions || []), comment.user_id]);
    const root = document.createElement('div');
    root.append(DOMPurify.sanitize(toHtml(comment.body), SANITIZE));

    root.querySelectorAll('span').forEach((span) => {
        const { type, id, color } = span.dataset;
        const keep = type ? type === 'mention' && notified.has(Number(id)) : color;
        if (!keep) span.replaceWith(...span.childNodes);
    });
    root.normalize();
    highlightTypedNames(root, people, notified);

    root.querySelectorAll('[data-type]').forEach((span) => {
        span.className = 'rcmi-mention';
        // "@lucia" → say who that is.
        const name = people.find(person => person.id === Number(span.dataset.id))?.display_name;
        if (name && span.textContent !== `@${name}`) span.title = name;
    });
    root.querySelectorAll('a[href]').forEach((link) => {
        link.target = '_blank';
        link.rel = 'noopener';
    });
    return root.innerHTML;
}

/** Drop the blank lines left above or below the text before saving. */
export function trimBlankLines(html) {
    const blank = '<p>(?:\\s|&nbsp;|<br\\s*/?>)*</p>';
    return html.replace(new RegExp(`^(?:${blank})+|(?:${blank})+$`, 'g'), '');
}
