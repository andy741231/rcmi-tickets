/**
 * @mentions for RichTextEditor: type "@" to pick a person from a list.
 *
 * Stored markup is <span data-type="mention" data-id="12">@Name</span>. The ID
 * is what counts — the server notifies that person, so two people who share a
 * last name can't be mixed up.
 */

import Mention from '@tiptap/extension-mention';
import { VueRenderer } from '@tiptap/vue-3';
import MentionAutocomplete from '../components/MentionAutocomplete.vue';

const MAX_RESULTS = 8;

/** Lower-cased, accent-free words: "Peña, José A" → ["pena", "jose", "a"]. */
const words = (text) => text
    .normalize('NFD').replace(/\p{M}/gu, '')
    .toLowerCase()
    .split(/[\s,]+/)
    .filter(Boolean);

/**
 * People whose names start with the words typed, in any order ("jas pena",
 * "Pena, J"). A single word may also match mid-name, ranked lower.
 */
export function searchPeople(people, query) {
    if (/^\s/.test(query)) return []; // "meet @ 5pm" isn't a mention
    const terms = words(query);
    const ranked = [[], []];
    for (const person of people) {
        const names = words([person.display_name, person.user_login, person.first_name, person.last_name].filter(Boolean).join(' '));
        if (terms.every(term => names.some(name => name.startsWith(term)))) {
            ranked[0].push(person);
        } else if (terms.length === 1 && names.some(name => name.includes(terms[0]))) {
            ranked[1].push(person);
        }
    }
    return ranked.flat().slice(0, MAX_RESULTS);
}

/** Shows MentionAutocomplete at the caret; TipTap handles placement and dismissal. */
function popup() {
    let list;
    let unmount;
    const listProps = ({ items, command, editor }) => ({ items, command, textbox: editor.view.dom });

    return {
        onStart(props) {
            list = new VueRenderer(MentionAutocomplete, { editor: props.editor, props: listProps(props) });
            unmount = props.mount(list.element);
        },
        onUpdate(props) {
            if (!props.loading) list.updateProps(listProps(props));
        },
        onKeyDown({ event }) {
            return list.ref.onKeyDown(event);
        },
        onExit() {
            unmount();
            list.destroy();
        },
    };
}

/** @param {() => object[]} getPeople Read on every keystroke, so it may load late. */
export function mentionExtension(getPeople) {
    return Mention.extend({
        addAttributes() {
            return {
                ...this.parent?.(),
                // The visible text is the only copy of the name we store.
                label: {
                    default: null,
                    parseHTML: element => element.textContent.replace(/^@/, ''),
                    renderHTML: () => ({}),
                },
            };
        },
    }).configure({
        HTMLAttributes: { class: 'rcmi-mention' },
        deleteTriggerWithBackspace: true,
        suggestion: {
            allowSpaces: true, // names are "Last, First M"
            allowedPrefixes: [' ', '('],
            container: '.rcmi-tickets',
            items: ({ query }) => searchPeople(getPeople(), query),
            render: popup,
        },
    });
}
