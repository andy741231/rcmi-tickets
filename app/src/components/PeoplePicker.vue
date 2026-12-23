/**
 * Choose any number of people: a button showing who is chosen, which opens a
 * searchable list below it. The list pushes the page down rather than floating
 * over it, so it never covers what comes next.
 */
<template>
    <div ref="root" class="scroll-mb-16" @keydown.esc="onEscape">
        <button ref="trigger" type="button" :disabled="disabled"
            aria-haspopup="listbox" :aria-expanded="open" :aria-labelledby="`${labelledby} ${uid}-chosen`"
            class="group flex w-full items-center justify-between rounded-md border border-gray-200 bg-white p-2 text-left text-sm transition hover:border-red-300 hover:bg-gray-50/70 focus:border-red-500 focus:outline-none focus:ring-2 focus:ring-red-100"
            @click="open ? close() : show()" @keydown.down.prevent="show">
            <span :id="`${uid}-chosen`" class="min-w-0 flex-1">
                <span v-if="chosen.length" class="flex flex-col gap-1.5">
                    <span v-for="p in chosen" :key="p.id" class="flex items-center gap-2">
                        <img v-if="p.photo" :src="p.photo" alt="" class="h-6 w-6 flex-shrink-0 rounded-full object-cover" />
                        <span v-else class="rcmi-avatar h-6 w-6 text-xs flex-shrink-0" aria-hidden="true">{{ initials(p.display_name) }}</span>
                        <span class="truncate font-medium text-gray-800">{{ p.display_name }}</span>
                    </span>
                </span>
                <span v-else class="flex items-center gap-1.5 text-xs font-medium text-gray-500 group-hover:text-red-700">
                    <Icon name="plus" class="h-3.5 w-3.5" /> {{ placeholder }}
                </span>
            </span>
            <Icon name="chevron-right" class="ml-2 h-4 w-4 flex-shrink-0 text-gray-400 transition-transform duration-150 group-hover:text-red-700"
                :class="open ? 'rotate-90' : ''" />
        </button>

        <div v-if="open" class="mt-1.5 rounded-md border border-gray-200 bg-white p-2">
            <div class="relative mb-2">
                <Icon name="search" class="pointer-events-none absolute left-2 top-1/2 -translate-y-1/2 text-gray-400" />
                <input ref="searchInput" v-model="query" type="text" autocomplete="off"
                    role="combobox" aria-expanded="true" aria-autocomplete="list" aria-label="Search people"
                    :aria-controls="`${uid}-list`" :aria-activedescendant="matches[active] ? optionId(active) : undefined"
                    placeholder="Search people…" class="rcmi-input w-full py-1.5 pl-8 text-xs"
                    @keydown="onKeydown" />
            </div>
            <ul :id="`${uid}-list`" role="listbox" aria-multiselectable="true" :aria-labelledby="labelledby"
                class="max-h-52 space-y-0.5 overflow-y-auto">
                <!-- mousedown.prevent keeps the keyboard in the search box -->
                <li v-for="(p, i) in matches" :id="optionId(i)" :key="p.id"
                    role="option" :aria-selected="isChosen(p.id)"
                    class="flex cursor-pointer items-center gap-2 rounded-md px-2 py-1.5 text-xs"
                    :class="i === active ? 'bg-red-50' : ''"
                    @mousemove="active = i" @mousedown.prevent @click="toggle(p.id)">
                    <span class="flex h-4 w-4 flex-shrink-0 items-center justify-center rounded border transition"
                        :class="isChosen(p.id) ? 'border-red-600 bg-red-600 text-white' : 'border-gray-300 bg-white'">
                        <Icon v-if="isChosen(p.id)" name="check" class="h-3 w-3" />
                    </span>
                    <img v-if="p.photo" :src="p.photo" alt="" class="h-5 w-5 flex-shrink-0 rounded-full object-cover" />
                    <span v-else class="rcmi-avatar h-5 w-5 text-[10px] flex-shrink-0" aria-hidden="true">{{ initials(p.display_name) }}</span>
                    <span class="min-w-0 flex-1">
                        <span class="block truncate font-medium text-gray-800">{{ p.display_name }}</span>
                        <span v-if="p.user_email" class="block truncate text-[11px] text-gray-500">{{ p.user_email }}</span>
                    </span>
                </li>
            </ul>
            <p v-if="!matches.length" role="status" class="py-4 text-center text-xs text-gray-500">{{ emptyText }}</p>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, watch, nextTick, onBeforeUnmount } from 'vue';
import Icon from './Icon.vue';
import { initials, searchPeople } from '../lib/people.js';

const props = defineProps({
    modelValue:  { type: Array, required: true },       // chosen user IDs
    users:       { type: Array, default: () => [] },    // everyone who can be chosen
    known:       { type: Array, default: () => [] },    // people already chosen, who may no longer be in `users`
    labelledby:  { type: String, required: true },      // id of the visible label
    placeholder: { type: String, default: 'Choose people…' },
    emptyText:   { type: String, default: 'No matching people' }, // when a search finds nobody
    disabled:    { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue']);

const uid = `rcmi-people-${Math.random().toString(36).slice(2, 8)}`;
const optionId = (i) => `${uid}-option-${i}`;

const root = ref(null);
const trigger = ref(null);
const searchInput = ref(null);
const open = ref(false);
const query = ref('');
const active = ref(-1);        // option the arrow keys are on
const pinned = ref([]);        // chosen when the list opened: shown first, without rows jumping as people are ticked

const people = computed(() => [...new Map([...props.known, ...props.users].map(p => [p.id, p])).values()]);
const chosen = computed(() => props.modelValue.map(id => people.value.find(p => p.id === id)).filter(Boolean));
const matches = computed(() => {
    const rank = p => pinned.value.includes(p.id) ? 0 : 1;
    // A pasted address still finds its owner: only the part before "@" is searched.
    return searchPeople([...people.value].sort((a, b) => rank(a) - rank(b)), query.value.split('@')[0]);
});

// While searching, Enter picks the first match.
watch(query, q => { active.value = q.trim() ? 0 : -1; });

const isChosen = (id) => props.modelValue.includes(id);

function toggle(id) {
    emit('update:modelValue', isChosen(id) ? props.modelValue.filter(x => x !== id) : [...props.modelValue, id]);
}

async function show() {
    if (open.value) return;
    pinned.value = [...props.modelValue];
    query.value = '';
    active.value = -1;
    open.value = true;
    document.addEventListener('click', onDocumentClick);
    await nextTick();
    searchInput.value?.focus();
    root.value?.scrollIntoView({ block: 'nearest' }); // the whole list, and the Save button under it
}

function close() {
    open.value = false;
    document.removeEventListener('click', onDocumentClick);
}

// On click, not mousedown: closing moves everything below up, which would pull
// a button away from under the pointer before its own click is counted.
function onDocumentClick(e) {
    if (!e.composedPath().includes(root.value)) close();
}

function onEscape(e) {
    if (!open.value) return;
    e.stopPropagation();
    close();
    trigger.value.focus();
}

async function onKeydown(e) {
    if (e.key === 'ArrowDown') {
        active.value = Math.min(active.value + 1, matches.value.length - 1);
    } else if (e.key === 'ArrowUp') {
        active.value = Math.max(active.value - 1, 0);
    } else if (e.key === 'Enter') {
        if (matches.value[active.value]) {
            toggle(matches.value[active.value].id);
            e.target.select(); // typing now starts the next search
        }
    } else {
        return;
    }
    e.preventDefault();
    await nextTick();
    document.getElementById(optionId(active.value))?.scrollIntoView({ block: 'nearest' });
}

onBeforeUnmount(close);

defineExpose({ focus: () => trigger.value?.focus() });
</script>
