 <template>
    <div v-if="editor" class="rcmi-rte border border-gray-300 rounded-md overflow-hidden focus-within:ring-2 focus-within:ring-red-300 focus-within:border-red-400">
        <!-- Toolbar. mousedown.prevent: clicking a button must not take focus from the text -->
        <div class="flex flex-wrap items-center gap-0.5 border-b border-gray-200 bg-gray-50 px-2 py-1.5" @mousedown.prevent>
            <button type="button" @click="editor.chain().focus().toggleBold().run()"
                :class="['rcmi-rte-btn', { 'rcmi-rte-btn-active': editor.isActive('bold') }]"
                title="Bold (Ctrl+B)">
                <strong>B</strong>
            </button>
            <button type="button" @click="editor.chain().focus().toggleItalic().run()"
                :class="['rcmi-rte-btn', { 'rcmi-rte-btn-active': editor.isActive('italic') }]"
                title="Italic (Ctrl+I)">
                <em>I</em>
            </button>
            <template v-if="textColors">
                <button v-for="(title, color) in TEXT_COLORS" :key="color" type="button"
                    @click="editor.chain().focus().toggleMark('textColor', { color }).run()"
                    :class="['rcmi-rte-btn', { 'rcmi-rte-btn-active': editor.isActive('textColor', { color }) }]"
                    :title="title">
                    <strong :data-color="color">A</strong>
                </button>
            </template>
            <span class="mx-0.5 w-px self-stretch bg-gray-300"></span>
            <button type="button" @click="editor.chain().focus().toggleBulletList().run()"
                :class="['rcmi-rte-btn', { 'rcmi-rte-btn-active': editor.isActive('bulletList') }]"
                title="Bullet list">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="8" x2="21" y1="6" y2="6"/><line x1="8" x2="21" y1="12" y2="12"/><line x1="8" x2="21" y1="18" y2="18"/><line x1="3" x2="3.01" y1="6" y2="6"/><line x1="3" x2="3.01" y1="12" y2="12"/><line x1="3" x2="3.01" y1="18" y2="18"/></svg>
            </button>
            <button type="button" @click="editor.chain().focus().toggleOrderedList().run()"
                :class="['rcmi-rte-btn', { 'rcmi-rte-btn-active': editor.isActive('orderedList') }]"
                title="Numbered list">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="10" x2="21" y1="6" y2="6"/><line x1="10" x2="21" y1="12" y2="12"/><line x1="10" x2="21" y1="18" y2="18"/><path d="M4 6h1v4"/><path d="M4 10h2"/><path d="M6 18H4c0-1 2-2 2-3s-1-1.5-2-1"/></svg>
            </button>
            <span class="mx-0.5 w-px self-stretch bg-gray-300"></span>
            <button type="button" @click="openLinkDialog"
                :class="['rcmi-rte-btn', { 'rcmi-rte-btn-active': editor.isActive('link') }]"
                title="Insert link">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
            </button>
            <button v-if="editor.isActive('link')" type="button" @click="editor.chain().focus().unsetLink().run()"
                class="rcmi-rte-btn" title="Remove link">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
            </button>
        </div>

        <!-- Link dialog -->
        <div v-if="linkOpen" class="border-b border-gray-200 bg-blue-50 px-2.5 py-2">
            <div class="flex items-center gap-1.5">
                <input ref="linkInputRef" v-model="linkUrl" type="text" inputmode="url" placeholder="https://example.com"
                    class="rcmi-input flex-1 text-sm py-1" aria-label="Link address" :aria-invalid="linkInvalid"
                    @input="linkInvalid = false" @keydown.enter.prevent="setLink" @keydown.escape="closeLinkDialog" />
                <button type="button" @click="setLink" class="rcmi-button-primary px-2.5 py-1 text-xs">Apply</button>
                <button type="button" @click="closeLinkDialog" class="rcmi-button-ghost px-2 py-1 text-xs">Cancel</button>
            </div>
            <p v-if="linkInvalid" class="mt-1 text-xs font-medium text-red-700" role="alert">Enter a web or email address, such as https://uh.edu.</p>
        </div>

        <!-- Editor area -->
        <div class="rcmi-rte-content">
            <editor-content :editor="editor" />
        </div>
    </div>
</template>

<script setup>
import { ref, watch, onBeforeUnmount, nextTick } from 'vue';
import { useEditor, EditorContent } from '@tiptap/vue-3';
import StarterKit from '@tiptap/starter-kit';
import Link from '@tiptap/extension-link';
import { Placeholder } from '@tiptap/extensions';
import { mentionExtension } from '../lib/mentions.js';
import { TextColor, TEXT_COLORS } from '../lib/textColor.js';

const props = defineProps({
    modelValue:   { type: String, default: '' },
    placeholder:  { type: String, default: '' },
    ariaLabel:    { type: String, default: null },
    mentionUsers: { type: Array, default: null }, // null: no @mentions
    textColors:   { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue']);

const linkOpen = ref(false);
const linkUrl = ref('');
const linkInvalid = ref(false);
const linkInputRef = ref(null);

// Only link text that is clearly an address. TipTap's default also links any
// "name.tld", which turns file names like poster.ai or logos.zip into links.
const AUTO_LINK = /^(https?:\/\/|mailto:|www\.)|^[^\s@/]+@|^[^\s@/]+\.(com|edu|gov|net|org)([/?#]|$)/i;

/** Text-free content counts as '', so callers can check for an empty message. */
const valueOf = (editor) => (editor.getText().trim() ? editor.getHTML() : '');

const editor = useEditor({
    content: props.modelValue,
    extensions: [
        StarterKit.configure({
            heading: false,
            codeBlock: false,
            blockquote: false,
            horizontalRule: false,
            // The server strips these on save, so don't offer them.
            underline: false,
            strike: false,
            code: false,
            link: false, // configured below
        }),
        Link.configure({
            openOnClick: false,
            defaultProtocol: 'https',
            shouldAutoLink: text => AUTO_LINK.test(text),
            HTMLAttributes: { class: 'text-red-700 underline' },
        }),
        Placeholder.configure({ placeholder: () => props.placeholder }),
        ...(props.mentionUsers ? [mentionExtension(() => props.mentionUsers)] : []),
        ...(props.textColors ? [TextColor] : []),
    ],
    editorProps: {
        attributes: {
            class: 'prose prose-sm max-w-none p-3 min-h-[6rem] focus:outline-none',
            'aria-multiline': 'true',
            ...(props.ariaLabel ? { 'aria-label': props.ariaLabel } : {}),
        },
    },
    onUpdate: ({ editor }) => emit('update:modelValue', valueOf(editor)),
});

// Sync external modelValue changes into the editor. Compared against the value
// we emit, not the raw HTML: deleting the text of a list item emits '', and
// that coming back must not wipe the (still open) list.
watch(() => props.modelValue, (val) => {
    if (editor.value && (val || '') !== valueOf(editor.value)) {
        editor.value.commands.setContent(val || '', { emitUpdate: false });
    }
});

function openLinkDialog() {
    if (!editor.value) return;
    const prev = editor.value.getAttributes('link').href || '';
    linkUrl.value = prev;
    linkInvalid.value = false;
    linkOpen.value = true;
    nextTick(() => linkInputRef.value?.focus());
}

function closeLinkDialog() {
    linkOpen.value = false;
    editor.value?.commands.focus();
}

/** "uh.edu/x" → https://uh.edu/x, "jo@uh.edu" → mailto:…, '' if it's neither. */
function toHref(typed) {
    if (/^(https?:\/\/|mailto:|tel:)\S/i.test(typed)) return typed;
    if (/^[^\s@/]+@[^\s@/]+\.[^\s@/]+$/.test(typed)) return `mailto:${typed}`;
    if (/^[^\s/]+\.[^\s/]+(\/\S*)?$/.test(typed)) return `https://${typed}`;
    return '';
}

function setLink() {
    if (!editor.value) return;
    const typed = linkUrl.value.trim();
    const href = toHref(typed);
    linkInvalid.value = !!typed && !href;
    if (linkInvalid.value) return;

    const chain = editor.value.chain().focus();
    if (!typed) {
        chain.unsetLink();
    } else if (editor.value.state.selection.empty && !editor.value.isActive('link')) {
        // Nothing selected: the address itself becomes the link text.
        chain.insertContent([
            { type: 'text', text: typed, marks: [{ type: 'link', attrs: { href } }] },
            { type: 'text', text: ' ' },
        ]);
    } else {
        // Leave the caret after the link, so what's typed next neither replaces
        // the linked text nor becomes part of it.
        chain.extendMarkRange('link').setLink({ href })
            .command(({ tr, commands }) => commands.setTextSelection(tr.selection.to))
            .unsetMark('link');
    }
    chain.run();
    linkOpen.value = false;
}

/** Puts the caret at the end. Scrolling is left to the caller. */
function focus() {
    editor.value?.commands.focus('end', { scrollIntoView: false });
}
defineExpose({ focus });

onBeforeUnmount(() => {
    editor.value?.destroy();
});
</script>

<style>
/* RTE toolbar buttons */
.rcmi-rte-btn {
    @apply inline-flex items-center justify-center h-7 w-7 rounded text-sm text-gray-600 hover:bg-gray-200 hover:text-gray-900 transition-colors;
}
.rcmi-rte-btn-active {
    @apply bg-gray-200 text-red-700;
}

/* RTE content area – base typography for email-like content */
.rcmi-rte-content .ProseMirror {
    outline: none;
    min-height: 6rem;
    font-size: 14px;
    line-height: 1.6;
    color: #1f2937;
}
.rcmi-rte-content .ProseMirror p {
    margin: 0 0 0.5rem 0;
}
.rcmi-rte-content .ProseMirror p:last-child {
    margin-bottom: 0;
}
.rcmi-rte-content .ProseMirror ul,
.rcmi-rte-content .ProseMirror ol {
    padding-left: 1.5rem;
    margin: 0 0 0.5rem 0;
}
.rcmi-rte-content .ProseMirror ul {
    list-style: disc;
}
.rcmi-rte-content .ProseMirror ol {
    list-style: decimal;
}
.rcmi-rte-content .ProseMirror li {
    margin-bottom: 0.125rem;
}
.rcmi-rte-content .ProseMirror a {
    color: #c8102e;
    text-decoration: underline;
}
.rcmi-rte-content .ProseMirror p.is-editor-empty:first-child::before {
    color: #9ca3af;
    content: attr(data-placeholder);
    float: left;
    height: 0;
    pointer-events: none;
}
</style>
