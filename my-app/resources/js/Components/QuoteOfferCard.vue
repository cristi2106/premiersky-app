<script setup>
import Checkbox from '@/Components/Checkbox.vue';
import InputLabel from '@/Components/InputLabel.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    offer: {
        type: Object,
        required: true,
    },
    // Whether the quotation panel above already has a client selected —
    // Generate Contract needs one (a Contract always belongs to a
    // client), so the button stays disabled until then rather than
    // failing after the fact. Owned by the parent (Quotes/Index.vue),
    // same reasoning as applyToAll below: it's quote-wide state, not
    // this card's own.
    hasClient: {
        type: Boolean,
        default: false,
    },
    // "Apply to all" — a quote-wide setting, so it's owned by the parent
    // (Quotes/Index.vue) rather than local state here, and handed to
    // every card so any of them can both drive and receive a sync. Only
    // the card the parent designates (the cheapest offer, i.e. this
    // quote's "Option 1") actually renders the checkbox.
    applyToAll: {
        type: Boolean,
        default: false,
    },
    // The last {type, value} committed by whichever card was edited
    // while applyToAll was on — null until that first happens. Kept as
    // a single shared object (rather than each card reaching into
    // siblings' state) so every card only ever needs to compare against
    // one source of truth.
    sharedCommission: {
        type: Object,
        default: null,
    },
    showApplyToAllCheckbox: {
        type: Boolean,
        default: false,
    },
    // Same idea as sharedCommission, for catering: the last {value} picked
    // on any card while "Apply to all" was on. A fresh object per
    // broadcast, so picking the same value again still propagates.
    sharedCatering: {
        type: Object,
        default: null,
    },
});

const emit = defineEmits(['update:applyToAll', 'commission-changed', 'catering-changed']);

// Local editable copies — the offer prop only reflects the last value the
// server confirmed, so typing shouldn't wait on a round-trip to show up.
//
// Three money figures live on an offer:
//   operator_price — the operator's own price (the bold line). Never
//     changes when commission or Price is edited.
//   Price (priceInput) — the final client price = operator_price +
//     commission. Editable; saved as final_price.
//   commission (type + value) — kept in two-way sync with Price below.
const round2 = (n) => Math.round((n + Number.EPSILON) * 100) / 100;
const fmt = (n) => String(round2(n));

// Operator price is only ever typed on an offer that has none yet (a
// manual quote's unpriced reference offer). A flag fixed at mount rather
// than "operator_price === null" so the input doesn't vanish mid-typing
// the moment the first debounced save lands.
const editingOperatorPrice = ref(props.offer.operator_price === null);
const operatorPriceInput = ref('');

const priceInput = ref(
    props.offer.final_price !== null
        ? fmt(props.offer.final_price)
        : (props.offer.operator_price !== null ? fmt(props.offer.operator_price) : '')
);
const offeredCurrency = ref(props.offer.offered_currency);
const commissionType = ref(props.offer.commission_type);
const commissionValue = ref(
    props.offer.commission_value !== null ? String(props.offer.commission_value) : ''
);
const saving = ref(false);
const savedAt = ref(null);
const selected = ref(props.offer.selected);
const savingSelection = ref(false);

// The currency to label money inputs/outputs with — the local pick if
// one's been made, otherwise whatever the server last confirmed.
const displayCurrency = computed(() => offeredCurrency.value || props.offer.offered_currency || '');

const operatorPrice = computed(() => props.offer.operator_price);

// --- Price <-> commission maths (mirrors QuoteOffer::calculateFinalPrice()) ---

const priceFromCommission = (op, type, value) => {
    if (!type || Number.isNaN(value)) {
        return op;
    }

    return round2(type === 'percentage' ? op * (1 + value / 100) : op + value);
};

const commissionFromPrice = (op, type, price) => {
    if (type === 'percentage') {
        return op > 0 ? round2(((price - op) / op) * 100) : 0;
    }

    return round2(price - op);
};

const currentPrice = () => parseFloat(priceInput.value);

// Price below operator price is allowed (negative commission) but flagged.
const belowOperatorPrice = computed(() => {
    const price = parseFloat(priceInput.value);

    return operatorPrice.value !== null && !Number.isNaN(price) && price < operatorPrice.value;
});

// Whole number + currency code — "39,000 EUR" — the app's standard
// display rule. Only the operator line uses it; the Price field below
// keeps its cents since a client price may have them.
const formatWhole = (value, currency) => {
    if (value === null || value === undefined) {
        return '—';
    }

    return `${Number(value).toLocaleString(undefined, { maximumFractionDigits: 0 })} ${currency ?? ''}`.trim();
};

// Year of make, Max PAX and Flight time collapsed into one line (e.g.
// "2011 · 8 PAX · 03:25") rather than three separate stat columns — the
// list reads as a compact scan of many offers, not one dialog-box-style
// card per offer. Distance isn't part of it; it's dropped entirely, and
// departure/arrival now live only in the shared schedule block above the
// list (see Quotes/Index.vue), since that's identical for every offer on
// the same trip.
const offerStats = computed(() => {
    const parts = [];

    // Aircraft category — the assigned tail's, or for a floating-fleet
    // offer derived from tails of the same type (see OfferPhotoResolver).
    if (props.offer.category) {
        parts.push(props.offer.category);
    }

    if (props.offer.year_of_make) {
        parts.push(props.offer.year_of_make);
    }

    if (props.offer.max_pax) {
        parts.push(`${props.offer.max_pax} PAX`);
    }

    if (props.offer.flight_duration) {
        parts.push(props.offer.flight_duration);
    }

    return parts.length > 0 ? parts.join(' · ') : '—';
});

// --- Saving ---
//
// One debounced save covers Price + commission together. `priceIsSource`
// records which side the user touched last: if it was Price, the typed
// figure is sent as final_price and stored exactly (the commission was
// derived from it, and a rounded percentage must never nudge it); if it
// was commission, only commission is sent and the server computes
// final_price itself.
let priceIsSource = false;
let saveDebounce = null;

const scheduleSave = () => {
    clearTimeout(saveDebounce);
    saveDebounce = setTimeout(save, 600);
};

let currencyDebounce = null;
let operatorDebounce = null;

// Currency saves on its own, independent of the price/commission save
// (QuoteOfferController::update() treats every field group as `sometimes`).
watch(offeredCurrency, () => {
    clearTimeout(currencyDebounce);
    currencyDebounce = setTimeout(saveCurrency, 600);
});

const onOperatorPriceInput = (raw) => {
    operatorPriceInput.value = raw;
    clearTimeout(operatorDebounce);
    operatorDebounce = setTimeout(saveOperatorPrice, 600);
};

// Typing the client Price: commission follows, per the selected type.
// With "None" selected, a Price that differs from the operator's flips the
// type to Fixed so the difference is recorded as commission rather than
// silently lost.
const onPriceInput = (raw) => {
    priceInput.value = raw;
    priceIsSource = true;

    const price = parseFloat(raw);
    const op = operatorPrice.value;

    if (op !== null && !Number.isNaN(price)) {
        if (!commissionType.value && round2(price) !== round2(op)) {
            commissionType.value = 'fixed';
        }

        if (commissionType.value) {
            commissionValue.value = fmt(commissionFromPrice(op, commissionType.value, price));
        }
    }

    scheduleSave();
    broadcastIfApplyToAll();
};

// Typing a commission: Price follows (operator price + commission).
const onCommissionValueInput = (raw) => {
    commissionValue.value = raw;
    priceIsSource = false;

    if (operatorPrice.value !== null) {
        priceInput.value = fmt(priceFromCommission(operatorPrice.value, commissionType.value, parseFloat(raw)));
    }

    scheduleSave();
    broadcastIfApplyToAll();
};

// Switching type converts the commission so Price stays put (e.g. 5%
// of 39,000 -> 1,950 fixed). "None" clears the commission, so Price
// returns to the operator's figure.
const onCommissionTypeChange = (newType) => {
    commissionType.value = newType;
    priceIsSource = false;

    const op = operatorPrice.value;

    if (!newType) {
        commissionValue.value = '';

        if (op !== null) {
            priceInput.value = fmt(op);
        }
    } else if (op !== null) {
        const price = currentPrice();

        if (!Number.isNaN(price)) {
            priceIsSource = true;
            commissionValue.value = fmt(commissionFromPrice(op, newType, price));
        }
    }

    scheduleSave();
    broadcastIfApplyToAll();
};

// "Apply to all" is a standing rule while checked, so whichever option is
// touched next becomes the new value for the rest. Only type + value are
// shared — each card then derives its own Price from its OWN operator
// price (see the sharedCommission watcher).
const broadcastIfApplyToAll = () => {
    if (props.applyToAll && !matchesSharedCommission()) {
        emit('commission-changed', { type: commissionType.value, value: commissionValue.value });
    }
};

// True once this card's own commission already equals sharedCommission —
// i.e. what we're looking at arrived *from* the sync (or this card
// originated it). Comparing values sidesteps Vue's watcher batching: a
// value either matches the broadcast or it doesn't. It also keeps the
// anchor card from recomputing its own Price from a rounded percentage.
const matchesSharedCommission = () =>
    props.sharedCommission !== null
    && props.sharedCommission.type === commissionType.value
    && props.sharedCommission.value === commissionValue.value;

// Checking the box is itself the "apply now" action — it must broadcast
// whatever this card (the anchor, since only it renders the checkbox)
// already holds at that moment, not wait for a further edit. Without
// this, ticking the box after already typing a commission is a no-op
// until you touch the field again, so stale commissions on other options
// would survive a checked "Apply to all". Unconditional — no
// matchesSharedCommission guard — because the whole point is to overwrite
// every other option's value with this one. Gated to the anchor card
// only: every card receives the same applyToAll prop, so without
// showApplyToAllCheckbox all of them would fire at once.
watch(
    () => props.applyToAll,
    (isOn) => {
        if (!isOn || !props.showApplyToAllCheckbox) {
            return;
        }

        emit('commission-changed', { type: commissionType.value, value: commissionValue.value });

        // Catering follows along -- but only once this option has one, so
        // ticking the box never wipes catering already set on the others.
        if (catering.value) {
            emit('catering-changed', { value: catering.value });
        }
    },
);

// Adopts a commission broadcast from whichever option was just edited,
// then recalculates this offer's Price from its own operator price.
watch(
    () => props.sharedCommission,
    (shared) => {
        if (!props.applyToAll || shared === null || matchesSharedCommission()) {
            return;
        }

        commissionType.value = shared.type;
        commissionValue.value = shared.value;
        priceIsSource = false;

        if (operatorPrice.value !== null) {
            priceInput.value = fmt(priceFromCommission(operatorPrice.value, shared.type, parseFloat(shared.value)));
        }

        scheduleSave();
    },
);

const save = async () => {
    // An empty field comes back as '' (and a number input may already
    // hold a Number) — so this can't assume either type going in.
    const raw = String(commissionValue.value ?? '').trim();
    const rawPrice = String(priceInput.value ?? '').trim();

    const payload = {
        commission_type: commissionType.value || null,
        commission_value: raw === '' ? null : raw,
    };

    if (priceIsSource) {
        payload.final_price = rawPrice === '' ? null : rawPrice;
    }

    saving.value = true;

    try {
        const { data } = await window.axios.patch(route('quote-offers.update', props.offer.id), payload);

        // Adopt the server's authoritative numbers — operator_price comes
        // back untouched, final_price is whatever was stored.
        props.offer.commission_type = data.offer.commission_type;
        props.offer.commission_value = data.offer.commission_value;
        props.offer.final_price = data.offer.final_price;
        savedAt.value = Date.now();
    } finally {
        saving.value = false;
    }
};

const saveCurrency = async () => {
    saving.value = true;

    try {
        const { data } = await window.axios.patch(route('quote-offers.update', props.offer.id), {
            offered_currency: offeredCurrency.value || null,
        });

        props.offer.offered_currency = data.offer.offered_currency;
        savedAt.value = Date.now();
    } finally {
        saving.value = false;
    }
};

const saveOperatorPrice = async () => {
    const raw = String(operatorPriceInput.value ?? '').trim();

    saving.value = true;

    try {
        const { data } = await window.axios.patch(route('quote-offers.update', props.offer.id), {
            operator_price: raw === '' ? null : raw,
        });

        props.offer.operator_price = data.offer.operator_price;
        props.offer.offered_price = data.offer.offered_price;
        props.offer.final_price = data.offer.final_price;

        // Price field starts out equal to the operator's price (no
        // commission yet), or follows the stored commission if one exists.
        priceInput.value = data.offer.final_price !== null ? fmt(data.offer.final_price) : '';
        savedAt.value = Date.now();
    } finally {
        saving.value = false;
    }
};

// --- Catering ---
//
// A select is one deliberate pick, so it saves immediately (no debounce),
// like the photo picker. Empty = not chosen: the PDF then has no line.
const cateringOptions = [
    { value: 'included', label: 'Included' },
    { value: 'not_included', label: 'Not included' },
    { value: 'snacks_drinks', label: 'Snacks and drinks only' },
];
const catering = ref(props.offer.catering ?? '');

const saveCatering = async () => {
    saving.value = true;

    try {
        const { data } = await window.axios.patch(route('quote-offers.update', props.offer.id), {
            catering: catering.value || null,
        });

        props.offer.catering = data.offer.catering;
        savedAt.value = Date.now();
    } finally {
        saving.value = false;
    }
};

const onCateringChange = (value) => {
    catering.value = value;
    saveCatering();

    if (props.applyToAll) {
        emit('catering-changed', { value });
    }
};

// Adopts a catering pick broadcast from another option under "Apply to all".
watch(
    () => props.sharedCatering,
    (shared) => {
        if (!props.applyToAll || shared === null || shared.value === catering.value) {
            return;
        }

        catering.value = shared.value;
        saveCatering();
    },
);

// --- Photos (INTERNAL) ---
//
// Which pictures the quote PDF will use for this offer, chosen on the
// server (OfferPhotoResolver): assigned tail -> same-operator tail of the
// same type -> aircraft type library, per slot. The note and thumbnails
// here are for the team only — the PDF never shows operator or
// registration. The picker overrides the automatic choice.
const photoSlots = [
    { slot: 1, label: 'Exterior' },
    { slot: 2, label: 'Cabin' },
];
const photoPickerOpen = ref(false);
const photoOptions = ref([]);
const loadingPhotoOptions = ref(false);
const savingPhotos = ref(false);
const photoError = ref(null);

const photoChoice = computed(() => {
    if (props.offer.photos.mode === 'tail' && props.offer.photos.tail_id) {
        return `tail:${props.offer.photos.tail_id}`;
    }

    return props.offer.photos.mode === 'library' ? 'library' : 'auto';
});

const togglePhotoPicker = async () => {
    photoPickerOpen.value = !photoPickerOpen.value;

    if (!photoPickerOpen.value || photoOptions.value.length > 0) {
        return;
    }

    loadingPhotoOptions.value = true;

    try {
        const { data } = await window.axios.get(route('quote-offers.photo-options', props.offer.id));
        photoOptions.value = data.tails;
    } finally {
        loadingPhotoOptions.value = false;
    }
};

const choosePhotos = async (choice) => {
    const payload = choice === 'auto'
        ? { photo_source: null }
        : (choice === 'library'
            ? { photo_source: 'library' }
            : { photo_source: 'tail', photo_tail_id: Number(choice.split(':')[1]) });

    savingPhotos.value = true;
    photoError.value = null;

    try {
        const { data } = await window.axios.patch(route('quote-offers.update', props.offer.id), payload);

        props.offer.photos = data.offer.photos;
        props.offer.category = data.offer.category;
    } catch (error) {
        photoError.value = error.response?.data?.message ?? 'Couldn\'t change the photos.';
    } finally {
        savingPhotos.value = false;
    }
};

// A checkbox toggle is a single deliberate click, not something to
// debounce like the commission text inputs — save it immediately.
const toggleSelected = async () => {
    savingSelection.value = true;

    try {
        const { data } = await window.axios.patch(route('quote-offers.update', props.offer.id), {
            selected: selected.value,
        });

        props.offer.selected = data.offer.selected;
    } finally {
        savingSelection.value = false;
    }
};

// Registered after toggleSelected is defined (const declarations aren't
// hoisted) so the checkbox saves immediately on every toggle — no
// debounce, since a click is already a single deliberate action.
watch(selected, toggleSelected);

// A full page navigation (not axios) — the server always redirects
// somewhere: this offer's own Contract edit page on success, or back
// here with a flash error if it couldn't build one (see
// QuoteOfferController::generateContract()). Guarded by hasClient
// itself (the button is also just disabled) since a plain page
// navigation has no in-flight state to gate a second click on the way
// axios calls elsewhere in this file do.
const generatingContract = ref(false);

const generateContract = () => {
    if (!props.hasClient || generatingContract.value) {
        return;
    }

    generatingContract.value = true;

    router.post(route('quote-offers.generate-contract', props.offer.id), {}, {
        onFinish: () => {
            generatingContract.value = false;
        },
    });
};
</script>

<template>
    <div class="card p-3 sm:p-4" :class="{ 'ring-2 ring-accent-500': selected }">
        <div class="flex items-start gap-3">
            <label class="flex items-center gap-2 pt-0.5" title="Include this offer when generating the client PDF">
                <Checkbox v-model:checked="selected" />
                <span class="sr-only">Include in client PDF</span>
            </label>

            <div>
                <p class="text-sm font-medium text-gray-900">
                    {{ offer.operator_name }}
                </p>
                <p class="mt-0.5 text-sm text-gray-600">
                    {{ offer.aircraft_type }}
                    <span v-if="offer.aircraft_registration">— {{ offer.aircraft_registration }}</span>
                    <span v-else class="text-gray-400">— floating fleet, no tail assigned</span>
                </p>
                <p class="mt-0.5 text-sm text-gray-500">{{ offerStats }}</p>

                <!-- INTERNAL: which pictures the quote PDF will use. -->
                <div class="mt-2 flex items-center gap-3">
                    <div class="flex shrink-0 gap-1.5">
                        <template v-for="photoSlot in photoSlots" :key="photoSlot.slot">
                            <img
                                v-if="offer.photos.thumbs[photoSlot.slot]"
                                :src="offer.photos.thumbs[photoSlot.slot]"
                                :alt="`${photoSlot.label} photo`"
                                loading="lazy"
                                class="h-12 w-[4.5rem] rounded-md border border-gray-200 object-cover"
                            />
                            <div
                                v-else
                                class="flex h-12 w-[4.5rem] items-center justify-center rounded-md border border-dashed border-gray-200 text-[10px] text-gray-400"
                            >
                                No {{ photoSlot.label.toLowerCase() }}
                            </div>
                        </template>
                    </div>

                    <div class="min-w-0 text-xs text-gray-500">
                        <p>{{ offer.photos.label }}</p>
                        <button
                            type="button"
                            class="-ml-1 inline-flex min-h-[32px] items-center rounded px-1 font-medium text-accent-600 hover:text-accent-700 focus:outline-none focus:ring-2 focus:ring-accent-500"
                            @click="togglePhotoPicker"
                        >
                            {{ photoPickerOpen ? 'Close' : 'Change photos' }}
                        </button>
                        <span class="ml-1 text-gray-400">internal — not on the PDF</span>
                    </div>
                </div>

                <div v-if="photoPickerOpen" class="mt-1">
                    <select
                        :value="photoChoice"
                        :disabled="savingPhotos || loadingPhotoOptions"
                        class="block w-full max-w-sm rounded-lg border-gray-300 py-2 pl-3 pr-8 text-sm text-gray-900 shadow-sm focus:border-accent-500 focus:ring-accent-500"
                        @change="choosePhotos($event.target.value)"
                    >
                        <option value="auto">Automatic</option>
                        <option value="library">Aircraft type library</option>
                        <option
                            v-for="option in photoOptions"
                            :key="option.id"
                            :value="`tail:${option.id}`"
                        >
                            {{ option.tail }} — {{ option.operator }} ({{ option.photos.length }} photo{{ option.photos.length === 1 ? '' : 's' }})
                        </option>
                    </select>
                    <p v-if="loadingPhotoOptions" class="mt-1 text-xs text-gray-400">Loading tails…</p>
                    <p v-else-if="photoOptions.length === 0" class="mt-1 text-xs text-gray-400">
                        No other tails of this aircraft type have photos.
                    </p>
                    <p v-if="photoError" class="mt-1 text-xs text-red-600">{{ photoError }}</p>
                </div>
                <p
                    v-if="!editingOperatorPrice"
                    class="mt-1 text-sm font-semibold text-gray-900"
                    title="Operator price — never changes when commission or Price is edited"
                >
                    {{ formatWhole(offer.operator_price, offer.offered_currency) }}
                </p>
                <div v-else class="mt-1">
                    <InputLabel value="Operator price" />
                    <input
                        :value="operatorPriceInput"
                        type="number"
                        min="0"
                        step="0.01"
                        class="mt-1 block w-32 rounded-lg border-gray-300 py-2 text-sm text-gray-900 shadow-sm focus:border-accent-500 focus:ring-accent-500"
                        placeholder="e.g. 25000"
                        @input="onOperatorPriceInput($event.target.value)"
                    />
                </div>
            </div>
        </div>

        <!-- Price + commission -->
        <div class="mt-3 flex flex-col gap-3 border-t border-gray-100 pt-3 sm:flex-row sm:items-end sm:justify-between">
            <div class="flex flex-wrap items-end gap-3">
                <div>
                    <InputLabel value="Price" />
                    <input
                        :value="priceInput"
                        type="number"
                        min="0"
                        step="0.01"
                        :disabled="operatorPrice === null"
                        class="mt-1 block w-32 rounded-lg border-gray-300 py-2 text-sm text-gray-900 shadow-sm focus:border-accent-500 focus:ring-accent-500 disabled:bg-gray-50"
                        :placeholder="operatorPrice === null ? 'Set operator price' : 'Client price'"
                        @input="onPriceInput($event.target.value)"
                    />
                </div>

                <div>
                    <InputLabel value="Currency" />
                    <select
                        v-model="offeredCurrency"
                        class="mt-1 rounded-lg border-gray-300 py-2 pl-3 pr-8 text-sm text-gray-900 shadow-sm focus:border-accent-500 focus:ring-accent-500"
                    >
                        <option :value="null">—</option>
                        <option value="EUR">EUR</option>
                        <option value="RON">RON</option>
                        <option value="USD">USD</option>
                    </select>
                </div>

                <div>
                    <InputLabel value="Commission" />
                    <select
                        :value="commissionType ?? ''"
                        :disabled="operatorPrice === null"
                        class="mt-1 rounded-lg border-gray-300 py-2 pl-3 pr-8 text-sm text-gray-900 shadow-sm focus:border-accent-500 focus:ring-accent-500"
                        @change="onCommissionTypeChange($event.target.value || null)"
                    >
                        <option value="">None</option>
                        <option value="percentage">Percentage</option>
                        <option value="fixed">Fixed amount</option>
                    </select>
                </div>

                <div v-if="commissionType">
                    <InputLabel
                        :value="commissionType === 'percentage'
                            ? 'Percent (%)'
                            : (displayCurrency ? `Amount (${displayCurrency})` : 'Amount')"
                    />
                    <input
                        :value="commissionValue"
                        type="number"
                        step="0.01"
                        @input="onCommissionValueInput($event.target.value)"
                        class="mt-1 block w-28 rounded-lg border-gray-300 py-2 text-sm text-gray-900 shadow-sm focus:border-accent-500 focus:ring-accent-500"
                        :placeholder="commissionType === 'percentage' ? 'e.g. 5' : 'e.g. 1500'"
                    />
                </div>

                <div>
                    <InputLabel value="Catering" />
                    <select
                        :value="catering"
                        class="mt-1 rounded-lg border-gray-300 py-2 pl-3 pr-8 text-sm text-gray-900 shadow-sm focus:border-accent-500 focus:ring-accent-500"
                        @change="onCateringChange($event.target.value)"
                    >
                        <option value="">— Not shown</option>
                        <option
                            v-for="option in cateringOptions"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </option>
                    </select>
                </div>

                <!-- Only this quote's cheapest offer (its "Option 1") shows
                     the toggle — applyToAll itself is quote-wide state
                     owned by the parent page and handed to every card, so
                     wherever it's edited from, the sync still applies to
                     all of them. -->
                <label
                    v-if="showApplyToAllCheckbox"
                    class="flex items-center gap-2 pb-2 text-sm text-gray-600"
                    title="While checked, editing this option's commission (type or value) or catering copies it to every other option in this quote"
                >
                    <Checkbox
                        :checked="applyToAll"
                        @update:checked="$emit('update:applyToAll', $event)"
                    />
                    Apply to all
                </label>

                <!-- Available on every offer regardless of its checkbox
                     above — which offer becomes the client PDF and which
                     becomes the contract are independent choices, so this
                     doesn't read `selected` at all. Only needs a client
                     chosen (a Contract always belongs to one); nothing
                     else here gates it, since aircraft/airport matching
                     is best-effort by design — see
                     QuoteOfferController::generateContract(). -->
                <SecondaryButton
                    type="button"
                    :disabled="!hasClient || generatingContract"
                    :title="hasClient ? undefined : 'Select a client first'"
                    @click="generateContract"
                >
                    {{ generatingContract ? 'Generating…' : 'Generate Contract' }}
                </SecondaryButton>

                <p class="text-xs text-gray-400" v-if="saving">Saving…</p>
                <p class="text-xs text-gray-400" v-else-if="savedAt">Saved</p>
            </div>

            <p v-if="belowOperatorPrice" class="text-xs text-amber-600">
                Price is below the operator price — commission is negative.
            </p>
        </div>
    </div>
</template>
