<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import Badge from '@/Components/Badge.vue';
import CreateManualQuoteModal from '@/Components/CreateManualQuoteModal.vue';
import DangerButton from '@/Components/DangerButton.vue';
import EmptyState from '@/Components/EmptyState.vue';
import InputLabel from '@/Components/InputLabel.vue';
import Modal from '@/Components/Modal.vue';
import Pagination from '@/Components/Pagination.vue';
import PdfActions from '@/Components/PdfActions.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SearchInput from '@/Components/SearchInput.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SwipeableListItem from '@/Components/SwipeableListItem.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { FolderOpen, Pencil, Trash2 } from 'lucide-vue-next';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { rememberQuoteListUrl } from '@/utils/quoteListUrl';

const props = defineProps({
    quotes: {
        type: Object,
        required: true,
    },
    filters: {
        type: Object,
        required: true,
    },
});

// --- Remember where we are, so a quote's "All quotes" link (and Back)
// return to this same page, search and filters. ---
const page = usePage();
watch(() => page.url, (url) => rememberQuoteListUrl(url), { immediate: true });

// --- Pull by Avinode trip ID / new manual quote (unchanged behaviour) ---
const tripIdInput = ref('');
const pulling = ref(false);

const pullEmails = () => {
    const value = tripIdInput.value.trim();

    if (value === '' || pulling.value) {
        return;
    }

    pulling.value = true;
    router.get(route('quotes.index'), { trip_id: value }, {
        onFinish: () => {
            pulling.value = false;
        },
    });
};

const createQuoteModalOpen = ref(false);

// --- Search and filters: all in the query string, so they survive page
// links, reloads and Back. Changing any of them starts again at page 1. ---
const search = ref(props.filters.search ?? '');
const status = ref(props.filters.status ?? '');
const from = ref(props.filters.from ?? '');
const to = ref(props.filters.to ?? '');

const hasFilters = computed(() => Boolean(props.filters.search || props.filters.status || props.filters.from || props.filters.to));

const applyFilters = () => {
    const query = Object.fromEntries(
        Object.entries({ search: search.value.trim(), status: status.value, from: from.value, to: to.value })
            .filter(([, value]) => value !== '' && value !== null)
    );

    router.get(route('quotes.index'), query, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: ['quotes', 'filters'],
    });
};

let searchTimer = null;
watch(search, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(applyFilters, 300);
});
watch([status, from, to], applyFilters);
onBeforeUnmount(() => clearTimeout(searchTimer));

const clearFilters = () => {
    search.value = '';
    status.value = '';
    from.value = '';
    to.value = '';
};

// --- Row display ---
const STATUS = {
    draft: { label: 'Draft', variant: 'neutral' },
    sent: { label: 'Sent', variant: 'info' },
    converted: { label: 'Converted to contract', variant: 'success' },
};

// Our reference ("K7QX-Q1") is the main ID; a quote from before trips
// existed shows its old quote number or label (see displayReference()).
const quoteLabel = (quote) => quote.reference;

const routeLabel = (quote) => {
    if (!quote.departure_icao || !quote.arrival_icao) {
        return '—';
    }

    const base = `${quote.departure_icao} → ${quote.arrival_icao}`;

    return quote.extra_legs > 0 ? `${base} (+${quote.extra_legs} leg${quote.extra_legs === 1 ? '' : 's'})` : base;
};

// A manual quote has its own schedule editor; an email quote is edited on
// its own page (offers, prices, client).
const editUrl = (quote) => (quote.is_manual ? route('quote-requests.schedule.edit', quote.id) : route('quotes.show', quote.id));

const PDF_UNAVAILABLE = 'Choose a client and select at least one priced offer to download the PDF.';

// --- Delete ---
// A quote whose contract is signed can't be deleted (the server refuses it
// too); one with an unsigned contract can, after a warning that it stays.
const SIGNED_CONTRACT_LOCK = "This quote has a signed contract and can't be deleted.";
const deleteForm = useForm({});
const quotePendingDeletion = ref(null);

const askToDelete = (quote) => {
    if (!quote.has_signed_contract) {
        quotePendingDeletion.value = quote;
    }
};

const deleteQuote = () => {
    deleteForm.delete(route('quote-requests.destroy', quotePendingDeletion.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            quotePendingDeletion.value = null;
        },
    });
};
</script>

<template>
    <Head title="Quotes" />

    <AdminLayout title="Quotes" full-width>
        <!-- Pull by Avinode trip ID / new manual quote -->
        <div class="flex flex-col gap-4 sm:flex-row">
            <div class="card flex-1 p-4 sm:p-6">
                <h2 class="text-sm font-medium text-gray-900">Pull emails for a trip</h2>

                <form class="mt-3 flex flex-col gap-3 sm:flex-row sm:items-end" @submit.prevent="pullEmails">
                    <div class="flex-1">
                        <InputLabel for="trip_id" value="Avinode trip ID" />
                        <TextInput
                            id="trip_id"
                            v-model="tripIdInput"
                            type="text"
                            class="mt-1 block w-full"
                            placeholder="e.g. TRP-123456"
                        />
                    </div>

                    <PrimaryButton
                        type="submit"
                        :class="{ 'opacity-25': pulling }"
                        :disabled="pulling || tripIdInput.trim() === ''"
                    >
                        {{ pulling ? 'Pulling…' : 'Pull Emails' }}
                    </PrimaryButton>
                </form>
            </div>

            <div class="card flex flex-col justify-center p-4 sm:w-64 sm:p-6">
                <h2 class="text-sm font-medium text-gray-900">Not from Avinode?</h2>
                <p class="mt-1 text-sm text-gray-600">Build a quote by hand instead.</p>
                <SecondaryButton type="button" class="mt-3 justify-center" @click="createQuoteModalOpen = true">
                    Create Manual Quote
                </SecondaryButton>
            </div>
        </div>

        <!-- Search and filters -->
        <div class="card mt-6 p-4">
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_auto_auto_auto] lg:items-end">
                <div class="sm:col-span-2 lg:col-span-1">
                    <InputLabel for="quote_search" value="Search" />
                    <SearchInput
                        id="quote_search"
                        v-model="search"
                        class="mt-1"
                        placeholder="Reference or Trip ID, Avinode ID, client, airport (ICAO or city)"
                    />
                </div>

                <div>
                    <InputLabel for="quote_status" value="Status" />
                    <select
                        id="quote_status"
                        v-model="status"
                        class="mt-1 block w-full rounded-lg border-gray-300 py-2 pl-3 pr-8 text-sm text-gray-900 shadow-sm focus:border-accent-500 focus:ring-accent-500"
                    >
                        <option value="">All statuses</option>
                        <option v-for="(meta, key) in STATUS" :key="key" :value="key">{{ meta.label }}</option>
                    </select>
                </div>

                <div>
                    <InputLabel for="quote_from" value="First flight from" />
                    <TextInput id="quote_from" v-model="from" type="date" class="mt-1 block w-full" :max="to || undefined" />
                </div>

                <div>
                    <InputLabel for="quote_to" value="to" />
                    <TextInput id="quote_to" v-model="to" type="date" class="mt-1 block w-full" :min="from || undefined" />
                </div>

                <button
                    v-if="hasFilters"
                    type="button"
                    class="min-h-[44px] rounded-lg px-3 text-sm font-medium text-gray-600 transition hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-500 sm:min-h-0 sm:py-2"
                    @click="clearFilters"
                >
                    Clear
                </button>
            </div>
        </div>

        <!-- Empty states -->
        <div v-if="quotes.data.length === 0" class="card mt-6">
            <EmptyState
                v-if="hasFilters"
                title="No quotes match"
                description="Try another search term, status or date range."
            >
                <SecondaryButton type="button" @click="clearFilters">Clear search and filters</SecondaryButton>
            </EmptyState>
            <EmptyState
                v-else-if="quotes.total > 0"
                title="No quotes on this page"
                description="This page is past the end of the list."
            >
                <Link :href="route('quotes.index')" class="text-sm font-medium text-accent-700 hover:underline">Go to page 1</Link>
            </EmptyState>
            <EmptyState
                v-else
                title="No quotes yet"
                description="Pull an Avinode trip by its ID above, or build a quote by hand."
            />
        </div>

        <template v-else>
            <!-- Desktop table (sm and up): compact row actions, icon only
                 with a tooltip below 1440px, icon + label above. -->
            <div class="card mt-6 hidden overflow-x-auto sm:block">
                <table class="w-full min-w-max divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wide text-gray-500 xl:px-5">Reference</th>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wide text-gray-500 xl:px-5">Avinode ID</th>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wide text-gray-500 xl:px-5">Client</th>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wide text-gray-500 xl:px-5">Route</th>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wide text-gray-500 xl:px-5">First Flight</th>
                            <th scope="col" class="px-4 py-2 text-right text-xs font-medium uppercase tracking-wide text-gray-500 xl:px-5">Offers</th>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wide text-gray-500 xl:px-5">Status</th>
                            <th scope="col" class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wide text-gray-500 xl:px-5">Created</th>
                            <th scope="col" class="relative px-4 py-2 xl:px-5"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 bg-white">
                        <tr
                            v-for="quote in quotes.data"
                            :key="quote.id"
                            class="transition-colors duration-150 ease-in-out hover:bg-gray-50"
                        >
                            <td class="whitespace-nowrap px-4 py-1.5 text-sm xl:px-5">
                                <Link :href="route('quotes.show', quote.id)" class="font-semibold text-gray-900 hover:underline">
                                    {{ quoteLabel(quote) }}
                                </Link>
                            </td>
                            <td class="whitespace-nowrap px-4 py-1.5 text-sm text-gray-600 xl:px-5">{{ quote.avinode_trip_id || '—' }}</td>
                            <td class="whitespace-nowrap px-4 py-1.5 text-sm text-gray-600 xl:px-5">
                                {{ quote.client_name || '—' }}
                            </td>
                            <td class="whitespace-nowrap px-4 py-1.5 text-sm text-gray-600 xl:px-5">{{ routeLabel(quote) }}</td>
                            <td class="whitespace-nowrap px-4 py-1.5 text-sm text-gray-600 xl:px-5">{{ quote.first_flight_date || '—' }}</td>
                            <td class="whitespace-nowrap px-4 py-1.5 text-right text-sm tabular-nums text-gray-600 xl:px-5">{{ quote.offers_count }}</td>
                            <td class="whitespace-nowrap px-4 py-1.5 text-sm xl:px-5">
                                <Badge :variant="STATUS[quote.status].variant">{{ STATUS[quote.status].label }}</Badge>
                            </td>
                            <td class="whitespace-nowrap px-4 py-1.5 text-sm text-gray-600 xl:px-5">{{ quote.created_at }}</td>
                            <td class="whitespace-nowrap px-4 py-1.5 text-sm xl:px-5">
                                <PdfActions
                                    :url="route('quote-requests.pdf', quote.id)"
                                    label="Download PDF"
                                    compact
                                    :disabled="!quote.can_download_pdf"
                                    :disabled-reason="PDF_UNAVAILABLE"
                                    class="justify-end"
                                >
                                    <template #before="{ buttonClass, labelClass, iconClass }">
                                        <Link :href="route('quotes.show', quote.id)" :class="buttonClass" title="Open">
                                            <FolderOpen :class="iconClass" aria-hidden="true" />
                                            <span :class="labelClass">Open</span>
                                        </Link>
                                    </template>
                                    <template #default="{ buttonClass, labelClass, iconClass }">
                                        <Link :href="editUrl(quote)" :class="buttonClass" :title="quote.is_manual ? 'Edit schedule' : 'Edit'">
                                            <Pencil :class="iconClass" aria-hidden="true" />
                                            <span :class="labelClass">Edit</span>
                                        </Link>
                                        <!-- aria-disabled, not disabled: keeps the explanation on hover and focus. -->
                                        <button
                                            type="button"
                                            :class="[
                                                buttonClass,
                                                quote.has_signed_contract
                                                    ? '!cursor-not-allowed !border-gray-200 !text-gray-400 hover:!bg-white'
                                                    : '!border-red-200 !text-red-700 hover:!bg-red-50 focus-visible:!ring-red-500',
                                            ]"
                                            :title="quote.has_signed_contract ? SIGNED_CONTRACT_LOCK : 'Delete'"
                                            :aria-disabled="quote.has_signed_contract ? 'true' : undefined"
                                            :aria-label="quote.has_signed_contract ? `Delete: ${SIGNED_CONTRACT_LOCK}` : undefined"
                                            @click="askToDelete(quote)"
                                        >
                                            <Trash2 :class="iconClass" aria-hidden="true" />
                                            <span :class="labelClass">Delete</span>
                                        </button>
                                    </template>
                                </PdfActions>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Mobile cards: swipe left to delete, as on Contracts. -->
            <div class="mt-6 space-y-4 sm:hidden">
                <SwipeableListItem
                    v-for="quote in quotes.data"
                    :key="quote.id"
                    :delete-label="`Delete quote ${quoteLabel(quote)}`"
                    :disabled="quote.has_signed_contract"
                    @delete="askToDelete(quote)"
                >
                    <div class="flex items-start justify-between gap-4">
                        <div class="min-w-0">
                            <Link :href="route('quotes.show', quote.id)" class="text-sm font-semibold text-gray-900">{{ quoteLabel(quote) }}</Link>
                            <p class="text-xs text-gray-500">{{ quote.avinode_trip_id ? `Avinode ${quote.avinode_trip_id}` : 'No Avinode ID' }}</p>
                            <p class="mt-1 truncate text-sm text-gray-600">{{ quote.client_name || 'No client yet' }}</p>
                            <p v-if="quote.has_signed_contract" class="mt-1 text-xs text-gray-500">{{ SIGNED_CONTRACT_LOCK }}</p>
                        </div>
                        <Badge class="shrink-0" :variant="STATUS[quote.status].variant">{{ STATUS[quote.status].label }}</Badge>
                    </div>

                    <dl class="mt-2 space-y-1 text-sm text-gray-600">
                        <div class="flex justify-between gap-4">
                            <dt class="text-gray-500">Route</dt>
                            <dd class="text-right">{{ routeLabel(quote) }}</dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-gray-500">First flight</dt>
                            <dd class="text-right">{{ quote.first_flight_date || '—' }}</dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-gray-500">Offers</dt>
                            <dd class="text-right">{{ quote.offers_count }}</dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-gray-500">Created</dt>
                            <dd class="text-right">{{ quote.created_at }}</dd>
                        </div>
                    </dl>

                    <PdfActions
                        :url="route('quote-requests.pdf', quote.id)"
                        label="PDF"
                        fill
                        :disabled="!quote.can_download_pdf"
                        :disabled-reason="PDF_UNAVAILABLE"
                        class="mt-4"
                    >
                        <template #before="{ buttonClass, iconClass }">
                            <Link :href="route('quotes.show', quote.id)" :class="buttonClass">
                                <FolderOpen :class="iconClass" aria-hidden="true" />
                                <span>Open</span>
                            </Link>
                        </template>
                        <template #default="{ buttonClass, iconClass }">
                            <Link :href="editUrl(quote)" :class="buttonClass">
                                <Pencil :class="iconClass" aria-hidden="true" />
                                <span>Edit</span>
                            </Link>
                        </template>
                    </PdfActions>
                </SwipeableListItem>
            </div>
        </template>

        <Pagination :meta="quotes" noun="quotes" numbered always-show class="mt-4" />

        <CreateManualQuoteModal :show="createQuoteModalOpen" @close="createQuoteModalOpen = false" />

        <Modal :show="quotePendingDeletion !== null" @close="quotePendingDeletion = null">
            <div class="p-6">
                <h2 class="text-lg font-medium text-gray-900">Delete quote?</h2>

                <p
                    v-if="quotePendingDeletion?.contract_references?.length"
                    class="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800"
                    role="alert"
                >
                    This quote has a contract ({{ quotePendingDeletion.contract_references.join(', ') }}). The contract will stay.
                </p>

                <p class="mt-3 text-sm text-gray-600">
                    Delete
                    <span class="font-medium text-gray-900">{{ quotePendingDeletion ? quoteLabel(quotePendingDeletion) : '' }}</span>
                    and all its offers? This cannot be undone.
                </p>

                <div class="mt-6 flex justify-end">
                    <SecondaryButton @click="quotePendingDeletion = null">Cancel</SecondaryButton>
                    <DangerButton class="ms-3" :loading="deleteForm.processing" @click="deleteQuote">Delete</DangerButton>
                </div>
            </div>
        </Modal>
    </AdminLayout>
</template>
