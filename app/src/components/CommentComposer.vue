<template>
    <div ref="root" class="rounded-lg border border-gray-200 bg-white p-4">
        <!-- Reply indicator -->
        <div v-if="replyTo" class="mb-3 flex items-center justify-between rounded-md bg-teal-50 px-3 py-2 text-sm text-teal-800">
            <span class="inline-flex items-center gap-1.5"><Icon name="reply" /> Replying to <strong>{{ replyName }}</strong></span>
            <button type="button" @click="cancel" :disabled="submitting" class="rounded p-0.5 text-teal-600 hover:text-teal-800 disabled:opacity-50" aria-label="Cancel reply">
                <Icon name="x" />
            </button>
        </div>

        <!-- Capture: Ctrl/Cmd+Enter posts instead of adding a line break in the editor -->
        <form @submit.prevent="submit"
            @keydown.ctrl.enter.capture.prevent.stop="submit"
            @keydown.meta.enter.capture.prevent.stop="submit">
            <RichTextEditor ref="editor" v-model="body"
                :placeholder="placeholder"
                :mention-users="mentionableUsers"
                text-colors
                aria-label="Comment body" />

            <!-- Attachment upload -->
            <div v-if="ticketId" class="mt-2">
                <button type="button" @click="$refs.commentFileInput.click()"
                    class="inline-flex items-center gap-1.5 text-xs font-semibold text-gray-600 hover:text-red-700">
                    <Icon name="paperclip" /> Attach file
                </button>
                <input ref="commentFileInput" type="file" multiple class="hidden" @change="onFilesSelected" />
            </div>

            <!-- Pending attachments -->
            <ul v-if="pendingAttachments.length > 0" class="mt-2 space-y-1">
                <li v-for="(a, i) in pendingAttachments" :key="i"
                    class="flex items-center justify-between rounded-md bg-gray-50 px-3 py-1.5 text-xs">
                    <span class="font-medium text-gray-700">{{ a.name }} ({{ formatSize(a.size) }})</span>
                    <div class="flex items-center gap-2">
                        <span v-if="a.status === 'uploading'" class="font-medium text-blue-600">Uploading…</span>
                        <span v-else-if="a.status === 'removing'" class="font-medium text-gray-500">Removing…</span>
                        <span v-else-if="a.status === 'done'" class="inline-flex items-center gap-1 font-medium text-emerald-700">
                            <Icon name="check" /> Ready
                        </span>
                        <span v-else-if="a.status === 'error'" class="inline-flex items-center gap-1 font-medium text-red-700">
                            <Icon name="alert" /> {{ a.error }}
                        </span>
                        <button v-if="!['uploading', 'removing'].includes(a.status)" type="button" @click="removePending(a)"
                            class="text-red-700 hover:text-red-800" aria-label="Remove attachment">&times;</button>
                    </div>
                </li>
            </ul>

            <!-- Submit -->
            <div class="mt-3 flex items-center justify-between">
                <p class="text-xs text-gray-500">@ to mention someone</p>
                <button type="submit" :disabled="!canSubmit"
                    class="rcmi-button-primary px-4 py-2 text-sm disabled:opacity-50">
                    {{ submitting ? 'Posting…' : submitLabel }}
                </button>
            </div>
        </form>
    </div>
</template>

<script setup>
import { ref, reactive, computed } from 'vue';
import { api } from '../api.js';
import RichTextEditor from './RichTextEditor.vue';
import Icon from './Icon.vue';
import { useToast } from '../composables/useToast.js';
import { trimBlankLines } from '../lib/commentBody.js';

const props = defineProps({
    ticketId:         { type: Number, required: true },
    replyTo:          { type: Object, default: null },
    mentionableUsers: { type: Array, default: () => [] },
    publicToken:      { type: String, default: '' },
});
const emit = defineEmits(['posted', 'cancel-reply']);

const toast = useToast();
const body = ref(''); // editor HTML, '' while there's no text
const submitting = ref(false);
const pendingAttachments = ref([]);
const root = ref(null);
const editor = ref(null);
const commentFileInput = ref(null);

const submitLabel = computed(() => props.replyTo ? 'Reply' : 'Comment');
const replyName = computed(() => props.replyTo?.user_name || 'Unknown user');
const placeholder = computed(() => props.replyTo ? `Reply to ${replyName.value}…` : 'Write a comment…');

const uploadedIds = computed(() => pendingAttachments.value
    .filter(a => a.status === 'done' && a.attachmentId)
    .map(a => a.attachmentId));
// Wait for uploads: posting mid-upload would leave the file off the comment.
const canSubmit = computed(() => !submitting.value
    && !pendingAttachments.value.some(a => a.status === 'uploading')
    && (body.value !== '' || uploadedIds.value.length > 0));

/** Bring the composer into view, ready to type. */
function focus() {
    editor.value?.focus();
    // Next frame: a newly opened editor gets its text area just after mounting,
    // and scrolling before that stops short.
    requestAnimationFrame(() => {
        const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        root.value?.scrollIntoView({ block: 'center', behavior: reducedMotion ? 'auto' : 'smooth' });
    });
}
defineExpose({ focus });

function onFilesSelected(e) {
    const files = Array.from(e.target.files);
    uploadAttachmentsBatch(files);
    e.target.value = '';
}

async function uploadAttachmentsBatch(files) {
    // Upload all files in a single request to avoid N× WordPress bootstrap overhead.
    const entries = [];
    for (const file of files) {
        if (file.size > 10 * 1024 * 1024) {
            pendingAttachments.value.push({ file, name: file.name, size: file.size, status: 'error', error: 'Exceeds 10MB', attachmentId: null });
        } else {
            // reactive(): results are written to the entry itself, because its
            // index changes if another file is removed during the upload.
            const entry = reactive({ file, name: file.name, size: file.size, status: 'uploading', error: null, attachmentId: null });
            pendingAttachments.value.push(entry);
            entries.push(entry);
        }
    }

    if (entries.length === 0) return;

    const cfg = window.rcmiTickets || {};
    const formData = new FormData();
    for (const { file } of entries) {
        formData.append('files[]', file);
    }

    // Use public endpoint when a public token is present
    let uploadUrl;
    const headers = {};
    if (props.publicToken) {
        const sep = cfg.apiBase.includes('?') ? '&' : '?';
        uploadUrl = `${cfg.apiBase}/public/attachments/${props.ticketId}${sep}token=${encodeURIComponent(props.publicToken)}`;
    } else {
        uploadUrl = `${cfg.apiBase}/tickets/${props.ticketId}/attachments`;
        headers['X-WP-Nonce'] = cfg.nonce;
    }

    try {
        const res = await fetch(uploadUrl, {
            method: 'POST',
            headers,
            credentials: 'same-origin',
            body: formData,
        });

        if (!res.ok) {
            const data = await res.json().catch(() => null);
            throw new Error(data?.message || 'Upload failed');
        }

        const data = await res.json();
        // Normalize: single-file returns the attachment object directly,
        // multi-file returns { items: [...], errors: [...] }
        const items = Array.isArray(data.items) ? data.items : (data.id ? [data] : []);
        const errors = data.errors || [];

        // Match results back to entries by name (order may differ)
        for (const entry of entries) {
            const sentAs = entry.name.replaceAll('"', '%22'); // how browsers send a quote in a file name
            const item = items.find(a => a.original_name === sentAs);
            if (item) {
                entry.status = 'done';
                entry.attachmentId = item.id;
                entry.deleteToken = item.delete_token; // guest uploads only
                if (cancelled) discard(entry);
            } else {
                const err = errors.find(e => e.name === sentAs);
                entry.status = 'error';
                entry.error = err ? err.error : 'Upload failed';
            }
        }
    } catch (e) {
        for (const entry of entries) {
            entry.status = 'error';
            entry.error = e.message;
        }
    }
}

/** Take an uploaded file off the ticket. One that is already gone counts as done. */
async function deleteUpload(entry) {
    const [path, params] = props.publicToken
        ? [`/public/attachments/${props.ticketId}/${entry.attachmentId}`,
            new URLSearchParams({ token: props.publicToken, delete_token: entry.deleteToken })]
        : [`/attachments/${entry.attachmentId}`];
    try {
        await api(path, { method: 'DELETE', params });
    } catch (e) {
        if (e.status !== 404) throw e;
    }
}

async function removePending(entry) {
    if (entry.attachmentId) {
        entry.status = 'removing';
        try {
            await deleteUpload(entry);
        } catch (e) {
            console.error('Failed to remove attachment:', e);
            entry.status = 'done';
            toast.error('Failed to remove the file. Please try again.');
            return;
        }
    }
    pendingAttachments.value = pendingAttachments.value.filter(a => a !== entry);
}

// Files go onto the ticket as soon as they're picked, so a cancelled reply has
// to take its own back off, including any that finish uploading afterwards.
let cancelled = false;

async function discard(entry) {
    try {
        await deleteUpload(entry);
    } catch (e) {
        console.error('Failed to remove attachment:', e);
        toast.error(`Couldn't remove "${entry.name}". It is still attached to the ticket.`);
    }
}

function cancel() {
    cancelled = true;
    pendingAttachments.value.filter(a => a.status === 'done').forEach(discard);
    emit('cancel-reply');
}

function formatSize(bytes) {
    if (bytes < 1024) return bytes + ' B';
    if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
    return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
}

async function submit() {
    if (!canSubmit.value) return;

    submitting.value = true;
    try {
        const payload = {
            body: trimBlankLines(body.value),
            ...(props.replyTo ? { parent_id: props.replyTo.id } : {}),
            ...(uploadedIds.value.length ? { attachment_ids: uploadedIds.value } : {}),
        };

        const params = new URLSearchParams();
        if (props.publicToken) {
            params.set('token', props.publicToken);
            payload.token = props.publicToken;
        }
        const path = props.publicToken
            ? `/public/tickets/${props.ticketId}/comments`
            : `/tickets/${props.ticketId}/comments`;

        const comment = await api(path, {
            method: 'POST',
            body: payload,
            params,
        });

        body.value = '';
        pendingAttachments.value = [];
        emit('posted', comment);
    } catch (e) {
        console.error('Failed to post comment:', e);
        toast.error('Failed to post comment');
    } finally {
        submitting.value = false;
    }
}
</script>
