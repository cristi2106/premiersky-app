<script setup>
import AdminLayout from '@/Layouts/AdminLayout.vue';
import AddOfferModal from '@/Components/AddOfferModal.vue';
import CreateManualQuoteModal from '@/Components/CreateManualQuoteModal.vue';
import EmptyState from '@/Components/EmptyState.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PdfActions from '@/Components/PdfActions.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import QuoteOfferCard from '@/Components/QuoteOfferCard.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowLeft } from 'lucide-vue-next';
import { quoteListUrl } from '@/utils/quoteListUrl';
import { computed, ref } from 'vue';

const props = defineProps({
    tripId: {
        type: String,
        default: '',
    },
    emails: {
        type: Array,
        required: true,
    },
    totalMatches: {
        type: Number,
        default: 0,
    },
    truncated: {
        type: Boolean,
        default: false,
    },
    searchScope: {
        type: String,
        default: null,
    },
    searchError: {
        type: String,
        default: null,
    },
    pulled: {
        type: Boolean,
        default: true,
    },
    offers: {
        type: Array,
        required: true,
    },
    quoteRequest: {
        type: Object,
        default: null,
    },
    // Set only when QuoteOfferController::generateContract() bailed out
    // before creating anything (no client selected, or no confident
    // schedule to build a leg from) and redirected back here instead of
    // to the new contract's edit page — see that method's own doc
    // comment.
    contractError: {
        type: String,
        default: null,
    },
});

// Local, editable copy of the trip ID field — props.tripId only reflects
// the last *submitted* search, so it shouldn't drive the input directly.
const tripIdInput = ref(props.tripId);
const pulling = ref(false);

const RELOAD_KEYS = [
    'tripId', 'emails', 'totalMatches', 'truncated', 'searchScope',
    'searchError', 'pulled', 'offers', 'quoteRequest',
];

const pullEmails = () => {
    const value = tripIdInput.value.trim();

    if (value === '' || pulling.value) {
        return;
    }

    pulling.value = true;

    router.get(
        route('quotes.index'),
        { trip_id: value },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: RELOAD_KEYS,
            onFinish: () => {
                pulling.value = false;
            },
        }
    );
};

const formatDate = (value) => {
    if (!value) {
        return '—';
    }

    return new Date(value).toLocaleString();
};

// Client-side only — the server already sends offers ordered by price
// ascending, so re-sorting here (rather than round-tripping to the
// server) is instant and keeps the "selected" checkboxes' saved state
// untouched either way.
const priceSort = ref('asc');

const sortedOffers = computed(() =>
    [...props.offers].sort((a, b) =>
        priceSort.value === 'asc'
            ? a.offered_price - b.offered_price
            : b.offered_price - a.offered_price
    )
);

// The trip's own schedule, shown once above the offer list — the server
// already picked the best available itinerary across every offer (see
// QuoteController::resolveTripSchedule()), so this is just the prop.
const tripSchedule = computed(() => props.quoteRequest?.schedule ?? null);

// Every leg of a multi-leg email quote, in flight order (a single-leg
// trip keeps the one-line summary it always had). See
// AvinodeQuoteEmailParser::summarizeItinerary().
const scheduleLegs = computed(() => {
    const legs = tripSchedule.value?.legs ?? [];

    return legs.length > 1 ? legs : [];
});

// Sum of every leg's flight time, the same "02:15" shape each leg uses —
// null when any leg has no time, so the total is never short.
const totalFlightTime = computed(() => {
    if (scheduleLegs.value.length === 0 || scheduleLegs.value.some((leg) => leg.flight_minutes == null)) {
        return null;
    }

    const minutes = scheduleLegs.value.reduce((sum, leg) => sum + leg.flight_minutes, 0);

    return `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;
});

// The email couldn't be read in full for at least one offer.
const legsWarning = computed(() => Boolean(props.quoteRequest?.legs_warning));

// A quote with no avinode_trip_id was created by hand (see
// QuoteRequestController::store()) — only that kind has an editable
// schedule (quote_request_legs); an email-pulled quote's keeps coming
// from parsed offer data, as it already did.
const isManualQuote = computed(() => props.quoteRequest !== null && !props.quoteRequest.avinode_trip_id);

// "Apply to all" for the commission fields below — quote-wide, so it
// lives here rather than inside any one QuoteOfferCard. Anchored to
// props.offers[0] (the cheapest offer, i.e. this quote's "Option 1" in
// both the server's own ordering and the generated PDF) rather than
// sortedOffers[0], so the checkbox stays put on the same card instead of
// jumping to a different one if the price-sort toggle above is flipped.
const applyCommissionToAll = ref(false);
// The last {type, value} committed by whichever offer was edited while
// applyCommissionToAll was checked; null until that first happens, so
// simply checking the box doesn't itself change anything.
const sharedCommission = ref(null);
const onCommissionChanged = (payload) => {
    sharedCommission.value = payload;
};

// Catering under "Apply to all" -- same pattern as sharedCommission.
const sharedCatering = ref(null);
const onCateringChanged = (payload) => {
    sharedCatering.value = { ...payload };
};

// --- Client-facing quotation PDF ---

const clientId = ref(props.quoteRequest?.client?.id ?? null);
const clientLabel = (client) => client.company_name || 'Untitled client';

const onClientSelect = async (option) => {
    if (!props.quoteRequest) {
        return;
    }

    await window.axios.patch(route('quote-requests.update', props.quoteRequest.id), {
        client_id: option?.id ?? null,
    });
};

// offers[].selected is mutated directly by QuoteOfferCard (same pattern it
// already uses for commission fields) — reading it here just needs the
// prop's reactivity, no extra event plumbing.
const hasSelectedOffers = computed(() => props.offers.some((offer) => offer.selected));

// A manual quote's auto-created reference offer (see QuoteOffer::forTail())
// starts with offered_price/offered_currency both null — meant to be filled
// in on the offer page afterward — and nothing stops it from being checked
// "selected" before that happens. QuoteRequestController::pdf() blocks that
// server-side too (belt and suspenders: this is the one that actually keeps
// the button from doing anything, since the server-side block only shows up
// after a whole new tab has already opened), but this is what stops the
// button from firing on an offer that's certain to fail rather than telling
// the user only after the fact.
const incompletePricedOffer = computed(() =>
    props.offers.find(
        (offer) => offer.selected && (offer.offered_price === null || offer.offered_currency === null)
    ) ?? null
);

const pdfHint = computed(() => {
    if (!clientId.value) {
        return 'Select a client to generate a quotation PDF.';
    }

    if (!hasSelectedOffers.value) {
        return 'Select at least one offer to generate a quotation PDF.';
    }

    if (incompletePricedOffer.value) {
        return `Offer for ${incompletePricedOffer.value.aircraft_type} is missing a price — please add one before generating the PDF.`;
    }

    return null;
});

// Download / Share / Open for the quote PDF: see PdfActions. Shown only
// once the quote is complete enough to render (pdfHint is null).
const quotePdfUrl = computed(() => (props.quoteRequest ? route('quote-requests.pdf', props.quoteRequest.id) : null));

// --- Manually-added offers ---
//
// For an operator that responded by phone or another channel instead of
// email — see AddOfferModal and QuoteOfferController::store(). Submitting
// it is a full Inertia redirect back to this same page (not an axios
// call), so the new offer arrives already merged into props.offers
// alongside everything else that changes with it (status) —
// nothing to reconcile locally here.
const addOfferModalOpen = ref(false);

// --- Manually-created quotes ---
//
// For a trip that never came through Avinode/email at all — see
// CreateManualQuoteModal and QuoteRequestController::store(). Submitting
// it redirects straight to the new quote's own offer page (by
// id, since it has no avinode_trip_id — see QuoteController::show()),
// so there's nothing to reconcile locally here
// either.
const createQuoteModalOpen = ref(false);

// True whenever there's an actual quote loaded to show the rest of the
// page for — either a trip_id pull/view (tripId non-empty) or a
// quote_request_id load (which can leave tripId empty, for a manually-
// created quote — see QuoteController::index()). Replaces a bare
// `tripId` check, which used to gate this whole section and would have
// hidden it entirely for a manual quote.
const hasActiveQuote = computed(() => props.tripId !== '' || props.quoteRequest !== null);

// Back to the Quotes list page (and search/filters) this quote was opened
// from — page 1 if it wasn't opened from the list.
const allQuotesUrl = quoteListUrl(route('quotes.index', undefined, false));
</script>

<template>
    <Head title="Quotes" />

    <AdminLayout title="Quotes">
        <Link
            :href="allQuotesUrl"
            class="-ml-2 mb-4 inline-flex min-h-[44px] items-center gap-1.5 rounded-lg px-2 text-sm font-medium text-gray-600 transition hover:text-gray-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-500 sm:min-h-0 sm:py-1"
        >
            <ArrowLeft class="h-4 w-4" aria-hidden="true" />
            All quotes
        </Link>

        <!-- Our reference ("K7QX-Q1") and the contract(s) of the same trip. -->
        <div v-if="quoteRequest" class="mb-4 flex flex-wrap items-baseline gap-x-4 gap-y-1">
            <h2 class="text-lg font-semibold text-gray-900">{{ quoteRequest.reference }}</h2>
            <span v-if="quoteRequest.avinode_trip_id" class="text-sm text-gray-500">Avinode {{ quoteRequest.avinode_trip_id }}</span>
            <span v-if="quoteRequest.trip_contracts?.length" class="text-sm text-gray-600">
                Contract{{ quoteRequest.trip_contracts.length === 1 ? '' : 's' }}:
                <Link
                    v-for="(contract, index) in quoteRequest.trip_contracts"
                    :key="contract.id"
                    :href="route('contracts.edit', contract.id)"
                    class="font-semibold text-accent-700 hover:underline"
                    :class="{ 'ml-2': index > 0 }"
                >
                    {{ contract.reference }}
                </Link>
            </span>
        </div>

        <div
            v-if="contractError"
            class="mb-6 rounded-lg bg-red-50 px-4 py-3 text-sm font-medium text-red-700"
        >
            {{ contractError }}
        </div>

        <div class="mt-6 flex flex-col gap-4 sm:flex-row">
            <div class="card flex-1 p-4 sm:p-6">
                <h2 class="text-sm font-medium text-gray-900">Pull emails for a trip</h2>

                <form
                    class="mt-3 flex flex-col gap-3 sm:flex-row sm:items-end"
                    @submit.prevent="pullEmails"
                >
                    <div class="flex-1">
                        <InputLabel for="trip_id" value="Avinode trip ID" />
                        <TextInput
                            id="trip_id"
                            v-model="tripIdInput"
                            type="text"
                            class="mt-1 block w-full"
                            placeholder="e.g. TRP-123456"
                            autofocus
                        />
                    </div>

                    <PrimaryButton
                        type="submit"
                        :class="{ 'opacity-25': pulling }"
                        :disabled="pulling || tripIdInput.trim() === ''"
                    >
                        <svg
                            v-if="pulling"
                            class="-ml-1 mr-2 h-4 w-4 animate-spin"
                            fill="none"
                            viewBox="0 0 24 24"
                        >
                            <circle
                                class="opacity-25"
                                cx="12"
                                cy="12"
                                r="10"
                                stroke="currentColor"
                                stroke-width="4"
                            />
                            <path
                                class="opacity-75"
                                fill="currentColor"
                                d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"
                            />
                        </svg>
                        {{ pulling ? 'Pulling…' : 'Pull Emails' }}
                    </PrimaryButton>
                </form>
            </div>

            <!-- For a trip that never came through Avinode/email at all —
                 see CreateManualQuoteModal and QuoteRequestController::store(). -->
            <div class="card flex flex-col justify-center p-4 sm:w-64 sm:p-6">
                <h2 class="text-sm font-medium text-gray-900">Not from Avinode?</h2>
                <p class="mt-1 text-sm text-gray-600">
                    Build a quote by hand instead.
                </p>
                <SecondaryButton
                    type="button"
                    class="mt-3 justify-center"
                    @click="createQuoteModalOpen = true"
                >
                    Create Manual Quote
                </SecondaryButton>
            </div>
        </div>

        <div
            v-if="searchError"
            class="mt-6 rounded-lg bg-red-50 px-4 py-3 text-sm font-medium text-red-700"
        >
            {{ searchError }}
        </div>

        <template v-else-if="hasActiveQuote">
            <template v-if="pulled">
                <p class="mt-6 text-sm text-gray-600">
                    {{ totalMatches }} email{{ totalMatches === 1 ? '' : 's' }} found for
                    <span class="font-medium text-gray-900">{{ tripId }}</span>
                </p>
                <p class="mt-1 text-xs text-gray-500">
                    <template v-if="searchScope === 'subject'">Searched subjects only.</template>
                    <template v-else-if="searchScope === 'subject_and_body'">
                        Subject-only search found nothing, so this also scanned message bodies.
                    </template>
                </p>
                <p v-if="truncated" class="mt-1 text-sm text-amber-700">
                    Showing the {{ emails.length }} most recent — narrow the trip ID to see the rest.
                </p>
            </template>
            <p v-else-if="tripId" class="mt-6 text-sm text-gray-600">
                Showing previously imported offers for
                <span class="font-medium text-gray-900">{{ tripId }}</span>
                — the mailbox wasn't checked again. Use Pull Emails above to
                pull the latest.
            </p>
            <p v-else class="mt-6 text-sm text-gray-600">
                Manually created quote<span v-if="quoteRequest?.reference_label">
                    — <span class="font-medium text-gray-900">{{ quoteRequest.reference_label }}</span></span>.
                No mailbox involved — use "Add Offer" below to add options as operators respond.
            </p>

            <div v-if="pulled && emails.length === 0" class="card mt-4">
                <EmptyState
                    title="No matching emails"
                    :description="`Nothing in the mailbox matched “${tripId}” in the subject or body. Double-check the trip ID, or try again once the operator has replied.`"
                />
            </div>

            <template v-else>
                <!-- Client-facing quotation: who it's for, and a PDF built
                     from whichever offers are checked below. Kept separate
                     from "Pull Emails" — generating a PDF never re-hits
                     the mailbox. -->
                <div class="card mt-6 p-4 sm:p-6">
                    <h2 class="text-sm font-medium text-gray-900">Client-facing quotation</h2>

                    <div class="mt-3 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                        <div class="max-w-sm flex-1">
                            <InputLabel for="quote_client" value="Client" />
                            <SearchableSelect
                                id="quote_client"
                                v-model="clientId"
                                :search-url="route('clients.search')"
                                :option-label="clientLabel"
                                :initial-label="quoteRequest?.client ? clientLabel(quoteRequest.client) : null"
                                placeholder="Search clients…"
                                class="mt-1"
                                @select="onClientSelect"
                            >
                                <template #option="{ option }">
                                    <span class="text-gray-900">{{ clientLabel(option) }}</span>
                                </template>
                            </SearchableSelect>
                        </div>

                        <div class="flex flex-col items-end">
                            <PdfActions
                                v-if="pdfHint === null && quotePdfUrl"
                                :url="quotePdfUrl"
                                preview
                                primary
                                class="justify-end"
                            />
                            <template v-else>
                                <PrimaryButton type="button" class="min-h-[44px] opacity-25" disabled>
                                    Download
                                </PrimaryButton>
                                <p v-if="pdfHint" class="mt-1 text-xs text-gray-500">{{ pdfHint }}</p>
                            </template>
                        </div>
                    </div>
                </div>

                <!-- Trip schedule — shown once, above the offers below,
                     since every one of them is the same trip on a
                     different aircraft: date/departure/arrival don't vary
                     by which option gets picked. Local time only, same as
                     each offer card used to show per-offer — see
                     AvinodeQuoteEmailParser, which never extracts the raw
                     email's UTC figures in the first place. -->
                <div v-if="tripSchedule || isManualQuote || legsWarning" class="card mt-6 p-4 sm:p-6">
                    <div class="flex items-center justify-between gap-3">
                        <h2 class="text-sm font-medium text-gray-900">Schedule</h2>

                        <!-- Only a manually-created quote's schedule lives
                             on quote_request_legs, editable here — an
                             email-pulled quote's keeps coming from the
                             parsed offer data instead, as it already did.
                             See QuoteRequestController::editSchedule(). -->
                        <Link
                            v-if="isManualQuote"
                            :href="route('quote-requests.schedule.edit', quoteRequest.id)"
                            class="shrink-0 inline-flex items-center rounded-lg border border-gray-300 px-2.5 py-1 text-xs font-medium text-gray-700 transition duration-150 ease-in-out hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-accent-500 focus:ring-offset-1"
                        >
                            {{ tripSchedule ? 'Edit Schedule' : 'Set Up Schedule' }}
                        </Link>
                    </div>

                    <p
                        v-if="legsWarning"
                        role="alert"
                        class="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800"
                    >
                        Some legs may be missing, check the email.
                    </p>

                    <!-- Multi-leg: one row per leg, with each leg's own
                         flight time and the trip total underneath. -->
                    <template v-if="scheduleLegs.length">
                        <ol class="mt-3 divide-y divide-gray-100 text-sm">
                            <li
                                v-for="(leg, index) in scheduleLegs"
                                :key="index"
                                class="flex flex-wrap items-baseline gap-x-3 gap-y-0.5 py-2"
                            >
                                <span class="w-12 shrink-0 text-xs font-medium uppercase tracking-wide text-gray-500">Leg {{ index + 1 }}</span>
                                <span class="w-24 shrink-0 text-gray-500">{{ leg.date || '—' }}</span>
                                <span class="text-gray-900">
                                    <span class="font-medium">{{ leg.departure_time || '—' }}</span>
                                    {{ leg.departure_airport || '—' }}
                                </span>
                                <span class="text-gray-400">→</span>
                                <span class="text-gray-900">
                                    <span class="font-medium">{{ leg.arrival_time || '—' }}</span>
                                    {{ leg.arrival_airport || '—' }}
                                </span>
                                <span class="ml-auto text-xs text-gray-500">
                                    <span v-if="leg.pax">{{ leg.pax }} PAX</span>
                                    <span v-if="leg.flight_duration"> · {{ leg.flight_duration }}</span>
                                </span>
                            </li>
                        </ol>
                        <p class="mt-1 border-t border-gray-100 pt-2 text-right text-xs text-gray-500">
                            Total flight time:
                            <span class="font-medium text-gray-900">{{ totalFlightTime || '—' }}</span>
                        </p>
                    </template>

                    <template v-else-if="tripSchedule">
                        <div class="mt-3 flex flex-wrap items-center justify-between gap-x-4 gap-y-1 text-sm">
                            <p class="text-gray-900">
                                <span class="font-medium">{{ tripSchedule.departure_time || '—' }}</span>
                                {{ tripSchedule.departure_airport || '—' }}
                            </p>
                            <p class="text-gray-400">→</p>
                            <p class="text-gray-900">
                                <span class="font-medium">{{ tripSchedule.arrival_time || '—' }}</span>
                                {{ tripSchedule.arrival_airport || '—' }}
                            </p>
                        </div>
                        <p class="mt-1 text-xs text-gray-500">
                            {{ tripSchedule.departure_date || '—' }}
                            <span v-if="tripSchedule.pax"> · {{ tripSchedule.pax }} PAX</span>
                            <span v-if="!tripSchedule.arrival_time"> · arrival time not quoted yet</span>
                        </p>
                    </template>
                    <p v-else class="mt-3 text-sm text-gray-500">
                        No schedule set up yet.
                    </p>
                </div>

                <!-- Offers — the parsed, structured, bookable result. Only
                     ACCEPTED aircraft lines ever become one of these; a
                     matched email that was all declines is expected to
                     contribute nothing here. -->
                <div class="mt-6 flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-sm font-medium text-gray-900">
                        Offers ({{ offers.length }})
                    </h2>

                    <div class="flex items-center gap-3">
                        <div v-if="offers.length > 1" class="flex items-center gap-2">
                            <label for="price_sort" class="text-xs text-gray-500">Sort by price</label>
                            <select
                                id="price_sort"
                                v-model="priceSort"
                                class="rounded-lg border-gray-300 py-1.5 pl-3 pr-8 text-sm text-gray-900 shadow-sm focus:border-accent-500 focus:ring-accent-500"
                            >
                                <option value="asc">Low to high</option>
                                <option value="desc">High to low</option>
                            </select>
                        </div>

                        <SecondaryButton type="button" @click="addOfferModalOpen = true">
                            Add Offer
                        </SecondaryButton>
                    </div>
                </div>

                <div v-if="offers.length === 0" class="card mt-2">
                    <EmptyState
                        title="No offers yet"
                        description="None of the matched emails had an accepted aircraft line — a declines-only thread still matches the search but has nothing to compare here."
                    />
                </div>

                <div v-else class="mt-2 space-y-2">
                    <QuoteOfferCard
                        v-for="offer in sortedOffers"
                        :key="offer.id"
                        :offer="offer"
                        :apply-to-all="applyCommissionToAll"
                        :shared-commission="sharedCommission"
                        :shared-catering="sharedCatering"
                        :show-apply-to-all-checkbox="offer.id === offers[0]?.id"
                        :has-client="clientId !== null"
                        @update:apply-to-all="applyCommissionToAll = $event"
                        @commission-changed="onCommissionChanged"
                        @catering-changed="onCateringChanged"
                    />
                </div>

                <!-- Raw matched emails — kept for reference/audit (also
                     covers matches that never produced an offer at all,
                     e.g. an all-declines thread), collapsed by default so
                     the offers above stay the focus. Only meaningful right
                     after an actual mailbox pull — a view-only history load
                     never fetched any email bodies to show here. -->
                <details v-if="pulled" class="mt-6 group">
                    <summary class="cursor-pointer text-sm font-medium text-gray-900 select-none">
                        Raw matched emails ({{ emails.length }})
                    </summary>

                    <div class="mt-2 space-y-4">
                        <div v-for="(email, index) in emails" :key="index" class="card p-4 sm:p-6">
                            <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                                <p class="text-sm font-medium text-gray-900">
                                    {{ email.subject || '(no subject)' }}
                                </p>
                                <p class="shrink-0 text-xs text-gray-500">
                                    {{ formatDate(email.date) }}
                                </p>
                            </div>
                            <p class="mt-1 text-sm text-gray-600">
                                From: {{ email.from || '—' }}
                            </p>

                            <pre class="mt-4 max-h-96 overflow-y-auto whitespace-pre-wrap break-words rounded-lg bg-gray-50 p-4 font-sans text-sm text-gray-700">{{ email.body || '(empty body)' }}</pre>
                        </div>
                    </div>
                </details>
            </template>
        </template>

        <!-- Add Offer -->
        <AddOfferModal
            v-if="quoteRequest"
            :show="addOfferModalOpen"
            :quote-request-id="quoteRequest.id"
            @close="addOfferModalOpen = false"
        />

        <!-- Create Manual Quote -->
        <CreateManualQuoteModal
            :show="createQuoteModalOpen"
            @close="createQuoteModalOpen = false"
        />

    </AdminLayout>
</template>
