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
import { searchPeople } from './people.js';

const MAX_RESULTS = 8;

/** Shows MentionAutocomplete at the caret; TipTap handles placement and dismissal. */
function popup() {
    let list;
    let unmount;
    const listProps = ({ items, command, editor }) => ({
        items,
        textbox: editor.view.dom,
        command(person) {
            const formatting = editor.state.selection.$from.marks();
            command(person);
            // The name goes in as plain text. Carry on in the same bold, color, etc.
            editor.view.dispatch(editor.state.tr.setStoredMarks(formatting));
        },
    });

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
            // "meet @ 5pm" isn't a mention
            items: ({ query }) => /^\s/.test(query) ? [] : searchPeople(getPeople(), query, MAX_RESULTS),
            render: popup,
        },
    });
}
