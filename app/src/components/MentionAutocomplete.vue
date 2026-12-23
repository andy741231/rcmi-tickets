<template>
    <!-- The root stays in place even with no matches: the editor positions it. -->
    <div id="rcmi-mention-list" class="z-50 max-w-[calc(100vw-2rem)] rounded-lg border border-gray-200 bg-white py-1 shadow-lg"
        :class="{ hidden: !items.length }" role="listbox" aria-label="People you can mention">
        <!-- mousedown.prevent keeps the caret in the editor while clicking -->
        <button v-for="(u, i) in items" :id="optionId(i)" :key="u.id" type="button" tabindex="-1"
            @mousedown.prevent
            @click="pick(i)"
            @mouseenter="highlighted = i"
            :class="i === highlighted ? 'bg-red-50 text-red-700' : 'text-gray-700'"
            class="flex w-full items-center gap-2 px-3 py-2 text-left text-sm"
            role="option" :aria-selected="i === highlighted">
            <span class="truncate font-semibold">{{ u.display_name }}</span>
            <span v-if="u.is_submitter" class="rounded bg-teal-50 px-1.5 py-0.5 text-xs font-medium text-teal-700">Submitter</span>
            <span v-else class="text-xs text-gray-500">{{ u.user_login }}</span>
        </button>
    </div>
</template>

<script setup>
import { ref, watch, onBeforeUnmount } from 'vue';

const props = defineProps({
    items:   { type: Array, default: () => [] },
    command: { type: Function, required: true },
    textbox: { type: Object, required: true }, // the editor's DOM element
});

const optionId = (index) => `rcmi-mention-${index}`;
const highlighted = ref(0);

watch(() => props.items, () => { highlighted.value = 0; });

// Focus never leaves the editor, so tell assistive tech which row is active.
watch([() => props.items, highlighted], () => {
    if (props.items.length) {
        props.textbox.setAttribute('aria-controls', 'rcmi-mention-list');
        props.textbox.setAttribute('aria-activedescendant', optionId(highlighted.value));
    } else {
        clearAria();
    }
}, { immediate: true, flush: 'post' });

onBeforeUnmount(clearAria);

function clearAria() {
    props.textbox.removeAttribute('aria-controls');
    props.textbox.removeAttribute('aria-activedescendant');
}

function pick(index) {
    const user = props.items[index];
    props.command({ id: user.id, label: user.display_name });
}

/** Returns true when the key was used, so the editor ignores it. */
function onKeyDown(event) {
    const count = props.items.length;
    if (!count) return false;
    if (event.key === 'ArrowDown') {
        highlighted.value = (highlighted.value + 1) % count;
    } else if (event.key === 'ArrowUp') {
        highlighted.value = (highlighted.value + count - 1) % count;
    } else if ((event.key === 'Enter' || event.key === 'Tab') && !event.shiftKey) {
        pick(highlighted.value);
    } else {
        return false;
    }
    return true;
}

defineExpose({ onKeyDown });
</script>
