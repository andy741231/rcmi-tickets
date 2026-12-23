<template>
    <div class="mx-auto max-w-4xl">
        <!-- Header -->
        <div class="mb-6">
            <nav class="rcmi-breadcrumb mb-3" aria-label="Breadcrumb">
                <router-link to="/">Tickets</router-link>
                <span class="rcmi-breadcrumb-sep">/</span>
                <span class="font-semibold text-gray-700">Staff</span>
            </nav>
            <h2 class="text-xl font-bold text-gray-900">Staff</h2>
            <p class="mt-1 text-sm text-gray-600">Only people on this list can be assigned to tickets. Approvers don't have to be on it.</p>
        </div>

        <div v-if="loadError" class="rcmi-card p-8 text-center text-sm text-gray-600">{{ loadError }}</div>
        <div v-else-if="!people" class="rcmi-card p-8 text-center text-sm text-gray-600">Loading staff…</div>
        <template v-else>
            <div class="rcmi-card mb-6 p-5">
                <h3 id="add-staff-label" class="rcmi-section-label mb-3">Add staff</h3>
                <PeoplePicker v-model="toAdd" :users="others" labelledby="add-staff-label" :disabled="saving"
                    empty-text="No one else by that name has signed in" />
                <p class="rcmi-field-help">People appear here once they have signed in to Tickets.</p>
                <div class="mt-4 flex justify-end">
                    <button type="button" @click="add" :disabled="!toAdd.length || saving"
                        class="rcmi-button-primary inline-flex items-center gap-1.5 px-3 py-2 text-sm disabled:opacity-50">
                        <Icon name="plus" /> Add{{ toAdd.length > 1 ? ` ${toAdd.length} people` : '' }}
                    </button>
                </div>
            </div>

            <h3 class="rcmi-section-label mb-3">On the list ({{ staff.length }})</h3>
            <div v-if="!staff.length" class="rcmi-card p-8 text-center text-sm text-gray-500">
                No staff yet, so nobody can be assigned to tickets.
            </div>
            <ul v-else class="rcmi-card divide-y divide-gray-100">
                <li v-for="p in staff" :key="p.id" class="flex items-center gap-4 px-4 py-3">
                    <img v-if="p.photo" :src="p.photo" alt="" class="h-9 w-9 flex-shrink-0 rounded-full object-cover" />
                    <span v-else class="rcmi-avatar h-9 w-9 flex-shrink-0 text-sm" aria-hidden="true">{{ initials(p.display_name) }}</span>
                    <div class="flex min-w-0 flex-1 flex-wrap items-center gap-x-4 gap-y-1">
                        <div class="min-w-[12rem] flex-1">
                            <p class="text-sm font-semibold text-gray-800">{{ p.display_name }}</p>
                            <p class="text-xs text-gray-500">{{ [p.job_title, p.department].filter(Boolean).join(' · ') || p.user_email }}</p>
                            <p v-if="p.chains.length" class="text-xs text-gray-500">Assigned automatically by: {{ p.chains.join(', ') }}</p>
                        </div>
                        <div class="ml-auto flex items-center gap-4">
                            <router-link v-if="p.open_tickets" :to="{ name: 'ticket-list', query: { assignee: p.id, status: OPEN_STATUSES } }"
                                class="text-xs font-medium text-gray-600 hover:text-red-700 hover:underline">{{ openTickets(p) }}</router-link>
                            <button type="button" @click="remove(p)" :disabled="saving" :aria-label="`Remove ${p.display_name}`"
                                class="rcmi-button-ghost px-2 py-1 text-xs text-red-700 hover:text-red-800 disabled:opacity-50">Remove</button>
                        </div>
                    </div>
                </li>
            </ul>
        </template>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { api } from '../api.js';
import Icon from '../components/Icon.vue';
import PeoplePicker from '../components/PeoplePicker.vue';
import { useToast } from '../composables/useToast.js';
import { initials } from '../lib/people.js';

// The tickets the server counts as open, for the link to them.
const OPEN_STATUSES = ['Pending Approval', 'Approved', 'In Progress', 'Rejected: Pending Revision'];

const toast = useToast();
const people = ref(null); // everyone who can open tickets
const loadError = ref('');
const toAdd = ref([]);
const saving = ref(false);

const staff = computed(() => people.value.filter(p => p.is_staff));
const others = computed(() => people.value.filter(p => !p.is_staff));

const openTickets = (p) => `${p.open_tickets} open ticket${p.open_tickets === 1 ? '' : 's'}`;

async function load() {
    try {
        people.value = (await api('/staff')).people;
    } catch (e) {
        loadError.value = e.message || 'Failed to load staff';
    }
}

async function save(path, options, message) {
    saving.value = true;
    try {
        people.value = (await api(path, options)).people;
        toast.success(message);
        return true;
    } catch (e) {
        toast.error(e.message || 'Failed to save');
        return false;
    } finally {
        saving.value = false;
    }
}

async function add() {
    const names = others.value.filter(p => toAdd.value.includes(p.id)).map(p => p.display_name);
    const message = names.length === 1 ? `${names[0]} added` : `${names.length} people added`;
    if (await save('/staff', { method: 'POST', body: { user_ids: toAdd.value } }, message)) {
        toAdd.value = [];
    }
}

function remove(p) {
    const effects = [`Remove ${p.display_name} from staff? They can no longer be assigned to tickets.`];
    if (p.open_tickets) effects.push(`They stay on ${openTickets(p)} until someone changes that.`);
    if (p.chains.length) effects.push(`No longer assigned automatically by: ${p.chains.join(', ')}.`);
    if (confirm(effects.join('\n\n'))) {
        save(`/staff/${p.id}`, { method: 'DELETE' }, `${p.display_name} removed`);
    }
}

onMounted(load);
</script>
