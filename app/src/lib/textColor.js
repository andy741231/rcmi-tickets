/**
 * Blue and red text for RichTextEditor, stored as <span data-color="red">.
 * Only these names exist: the server strips any other value, and style.css
 * decides what each one looks like.
 */

import { Mark } from '@tiptap/vue-3';

export const TEXT_COLORS = { blue: 'Blue text', red: 'Red text' };

export const TextColor = Mark.create({
    name: 'textColor',
    addAttributes() {
        return {
            color: {
                parseHTML: element => element.dataset.color,
                renderHTML: ({ color }) => ({ 'data-color': color }),
            },
        };
    },
    parseHTML() {
        return Object.keys(TEXT_COLORS).map(color => ({ tag: `span[data-color="${color}"]` }));
    },
    renderHTML({ HTMLAttributes }) {
        return ['span', HTMLAttributes, 0];
    },
});
