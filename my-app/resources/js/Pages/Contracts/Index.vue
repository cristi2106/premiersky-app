<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import Badge from '@/Components/Badge.vue';
import DangerButton from '@/Components/DangerButton.vue';
import EmptyState from '@/Components/EmptyState.vue';
import Modal from '@/Components/Modal.vue';
import Pagination from '@/Components/Pagination.vue';
import PdfActions from '@/Components/PdfActions.vue';
import PrimaryLinkButton from '@/Components/PrimaryLinkButton.vue';
import SearchInput from '@/Components/SearchInput.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SwipeableListItem from '@/Components/SwipeableListItem.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Pencil, Trash2 } from 'lucide-vue-next';
import { onBeforeUnmount, ref, watch } from 'vue';
import { signatureStatusLabel, signatureStatusVariant } from '@/utils/signatureStatus';

const props = defineProps({
    contracts: {
        type: Object,
        required: true,
    },
    filters: {
        type: Object,
        default: () => ({}),
    },
});

// Search by reference / Trip ID (any casing), old contract number, client
// or Avinode ID. Kept in the URL, so it survives paging and Back.
const search = ref(props.filters.search ?? '');
let searchTimer = null;
watch(search, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
        const value = search.value.trim();
        router.get(route('contracts.index'), value ? { search: value } : {}, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['contracts', 'filters'],
        });
    }, 300);
});
onBeforeUnmount(() => clearTimeout(searchTimer));

const form = useForm({});
const contractPendingDeletion = ref(null);

const statusVariant = (status) =>
    ({ draft: 'neutral', confirmed: 'info', completed: 'success' })[status] ?? 'neutral';

// Our reference ("K7QX-C") is the main ID, as on the Quotes list (the old
// contract number for a contract from before trips existed).
const contractLabel = (contract) => contract.reference;

const routeLabel = (contract) => {
    if (!contract.departure_icao || !contract.arrival_icao) {
        return '—';
    }

    const base = `${contract.departure_icao} → ${contract.arrival_icao}`;

    return contract.extra_legs > 0 ? `${base} (+${contract.extra_legs} leg${contract.extra_legs === 1 ? '' : 's'})` : base;
};

// A signed contract can never be deleted (the server refuses it too).
const SIGNED_LOCK = "This contract is signed and can't be deleted.";

const confirmDeletion = (contract) => {
    if (!contract.can_delete) {
        return;
    }

    contractPendingDeletion.value = contract;
};

const closeModal = () => {
    contractPendingDeletion.value = null;
};

const deleteContract = () => {
    form.delete(route('contracts.destroy', contractPendingDeletion.value.id), {
        preserveScroll: true,
        onSuccess: () => closeModal(),
    });
};
</script>

<template>
    <Head title="Contracts" />

    <AdminLayout title="Contracts">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <p class="text-sm text-gray-600">
                {{ contracts.total }} contract{{ contracts.total === 1 ? '' : 's' }}
            </p>

            <PrimaryLinkButton :href="route('contracts.create')">
                New Contract
            </PrimaryLinkButton>
        </div>

        <div class="card mt-6 p-4">
            <label for="contract_search" class="sr-only">Search contracts</label>
            <SearchInput
                id="contract_search"
                v-model="search"
                placeholder="Reference or Trip ID, client, Avinode ID"
            />
        </div>

        <div v-if="contracts.data.length === 0 && filters.search" class="card mt-6">
            <EmptyState
                title="No matching contracts"
                :description="`Nothing matches “${filters.search}”. Check the reference or Trip ID, or clear the search.`"
            >
                <SecondaryButton @click="search = ''">Clear search</SecondaryButton>
            </EmptyState>
        </div>

        <div v-else-if="contracts.data.length === 0" class="card mt-6">
            <EmptyState
                title="No contracts yet"
                description="Contracts carry pricing, legs and status through to a client-facing PDF — create the first one, or generate one straight from an accepted quote."
            >
                <PrimaryLinkButton :href="route('contracts.create')">
                    New Contract
                </PrimaryLinkButton>
            </EmptyState>
        </div>

        <template v-else>
            <!-- Desktop table (sm and up). Compact rows with small buttons:
                 icon only, with a tooltip, below 1440px; icon + label above.
                 Phones get the stacked cards below instead, with 44px targets. -->
            <div class="card mt-6 hidden overflow-x-auto sm:block">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wide text-gray-500 xl:px-5">
                                Reference
                            </th>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wide text-gray-500 xl:px-5">
                                Client
                            </th>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wide text-gray-500 xl:px-5">
                                Route
                            </th>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wide text-gray-500 xl:px-5">
                                Flight Date
                            </th>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wide text-gray-500 xl:px-5">
                                Status
                            </th>
                            <th scope="col" class="relative px-4 py-2 xl:px-5">
                                <span class="sr-only">Actions</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 bg-white">
                        <tr
                            v-for="contract in contracts.data"
                            :key="contract.id"
                            class="transition-colors duration-150 ease-in-out hover:bg-gray-50"
                        >
                            <td class="whitespace-nowrap px-4 py-1.5 text-sm xl:px-5">
                                <Link :href="route('contracts.edit', contract.id)" class="font-semibold text-gray-900 hover:underline">
                                    {{ contractLabel(contract) }}
                                </Link>
                            </td>
                            <td class="px-4 py-1.5 text-sm xl:px-5 max-w-[14rem] truncate text-gray-600" :title="contract.client_name">
                                {{ contract.client_name }}
                            </td>
                            <td class="px-4 py-1.5 text-sm xl:px-5 whitespace-nowrap text-gray-600">
                                {{ routeLabel(contract) }}
                            </td>
                            <td class="px-4 py-1.5 text-sm xl:px-5 whitespace-nowrap text-gray-600">
                                {{ contract.flight_date || '—' }}
                            </td>
                            <td class="px-4 py-1.5 text-sm xl:px-5 whitespace-nowrap">
                                <div class="flex flex-nowrap items-center gap-1">
                                    <Badge :variant="statusVariant(contract.status)">{{ contract.status }}</Badge>
                                    <Badge :variant="signatureStatusVariant(contract.signature_status)">{{ signatureStatusLabel(contract.signature_status) }}</Badge>
                                </div>
                            </td>
                            <td class="px-4 py-1.5 text-sm xl:px-5 whitespace-nowrap">
                                <PdfActions
                                    :url="route('contracts.pdf', contract.id)"
                                    preview
                                    compact
                                    class="justify-end"
                                    v-slot="{ buttonClass, labelClass, iconClass }"
                                >
                                    <Link :href="route('contracts.edit', contract.id)" :class="buttonClass" title="Edit">
                                        <Pencil :class="iconClass" aria-hidden="true" />
                                        <span :class="labelClass">Edit</span>
                                    </Link>
                                    <!-- aria-disabled, not disabled: keeps the explanation on hover and focus. -->
                                    <button
                                        type="button"
                                        :class="[
                                            buttonClass,
                                            contract.can_delete
                                                ? '!border-red-200 !text-red-700 hover:!bg-red-50 focus-visible:!ring-red-500'
                                                : '!cursor-not-allowed !border-gray-200 !text-gray-400 hover:!bg-white',
                                        ]"
                                        :title="contract.can_delete ? 'Delete' : SIGNED_LOCK"
                                        :aria-disabled="contract.can_delete ? undefined : 'true'"
                                        :aria-label="contract.can_delete ? undefined : `Delete: ${SIGNED_LOCK}`"
                                        @click="confirmDeletion(contract)"
                                    >
                                        <Trash2 :class="iconClass" aria-hidden="true" />
                                        <span :class="labelClass">Delete</span>
                                    </button>
                                </PdfActions>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Mobile stacked cards -->
            <div class="mt-6 space-y-4 sm:hidden">
                <SwipeableListItem
                    v-for="contract in contracts.data"
                    :key="contract.id"
                    :delete-label="`Delete contract ${contractLabel(contract)}`"
                    :disabled="!contract.can_delete"
                    @delete="confirmDeletion(contract)"
                >
                    <div class="flex items-start justify-between gap-4">
                        <div class="min-w-0">
                            <Link :href="route('contracts.edit', contract.id)" class="text-sm font-semibold text-gray-900">
                                {{ contractLabel(contract) }}
                            </Link>
                            <p class="truncate text-sm text-gray-600">{{ contract.client_name }}</p>
                            <p v-if="!contract.can_delete" class="mt-1 text-xs text-gray-500">{{ SIGNED_LOCK }}</p>
                        </div>
                        <div class="flex shrink-0 flex-wrap justify-end gap-1">
                            <Badge :variant="statusVariant(contract.status)">{{ contract.status }}</Badge>
                            <Badge :variant="signatureStatusVariant(contract.signature_status)">{{ signatureStatusLabel(contract.signature_status) }}</Badge>
                        </div>
                    </div>

                    <dl class="mt-2 space-y-1 text-sm text-gray-600">
                        <div class="flex justify-between gap-4">
                            <dt class="text-gray-500">Route</dt>
                            <dd class="text-right">{{ routeLabel(contract) }}</dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-gray-500">Flight Date</dt>
                            <dd class="text-right">{{ contract.flight_date || '—' }}</dd>
                        </div>
                    </dl>

                    <!-- Same actions as the desktop row, as one equal-width bar. -->
                    <PdfActions
                        :url="route('contracts.pdf', contract.id)"
                        preview
                        fill
                        class="mt-4"
                        v-slot="{ buttonClass, iconClass }"
                    >
                        <Link :href="route('contracts.edit', contract.id)" :class="buttonClass">
                            <Pencil :class="iconClass" aria-hidden="true" />
                            <span>Edit</span>
                        </Link>
                    </PdfActions>
                </SwipeableListItem>
            </div>
        </template>

        <Pagination :meta="contracts" class="mt-4" />

        <Modal :show="contractPendingDeletion !== null" @close="closeModal">
            <div class="p-6">
                <h2 class="text-lg font-medium text-gray-900">Delete contract?</h2>

                <p class="mt-1 text-sm text-gray-600">
                    Are you sure you want to delete the contract for
                    <span class="font-medium text-gray-900">{{
                        contractPendingDeletion?.client_name || 'this client'
                    }}</span>? This action cannot be undone.
                </p>

                <div class="mt-6 flex justify-end">
                    <SecondaryButton @click="closeModal">Cancel</SecondaryButton>

                    <DangerButton
                        class="ms-3"
                        :loading="form.processing"
                        @click="deleteContract"
                    >
                        Delete
                    </DangerButton>
                </div>
            </div>
        </Modal>
    </AdminLayout>
</template>
