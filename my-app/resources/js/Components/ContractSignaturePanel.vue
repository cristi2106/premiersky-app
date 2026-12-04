<script setup>
import Badge from '@/Components/Badge.vue';
import DangerButton from '@/Components/DangerButton.vue';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { signatureStatusLabel, signatureStatusVariant } from '@/utils/signatureStatus';
import { router, useForm } from '@inertiajs/vue3';
import { Check, Copy, Link2, Send, Share2 } from 'lucide-vue-next';
import { computed, ref } from 'vue';

const props = defineProps({
    contractId: { type: Number, required: true },
    reference: { type: String, required: true },
    signing: { type: Object, required: true },
});

const presetLabel = (hours) => ({ 24: '24 hours', 48: '48 hours', 168: '7 days' })[hours] ?? `${hours} hours`;

const showSendModal = ref(false);
const showCancelModal = ref(false);
const copied = ref(false);
const canShare = typeof navigator !== 'undefined' && typeof navigator.share === 'function';

// datetime-local value for "now + 7 days", in the browser's local time.
const defaultCustom = () => {
    const d = new Date(Date.now() + 7 * 864e5);
    d.setMinutes(d.getMinutes() - d.getTimezoneOffset());
    return d.toISOString().slice(0, 16);
};

const form = useForm({
    expiry: props.signing.default_expiry,
    custom_local: defaultCustom(),
    expires_at: null,
});

const reasonLabel = (reason) =>
    ({
        manual: 'cancelled manually',
        superseded: 'replaced by a newer link',
        contract_edited: 'cancelled because the contract was edited',
    })[reason] ?? 'cancelled';

const lastClosedText = computed(() => {
    const last = props.signing.last_closed;
    if (!last) return null;
    if (last.status === 'expired') return `The last link expired on ${last.at}.`;
    if (last.status === 'cancelled') return `The last link was ${reasonLabel(last.reason)} (${last.at}).`;
    return null;
});

const openSend = () => {
    form.clearErrors();
    form.expiry = props.signing.default_expiry;
    form.custom_local = defaultCustom();
    showSendModal.value = true;
};

const send = () => {
    form
        .transform((data) => ({
            expiry: data.expiry,
            // Send the custom moment as an absolute instant so the server
            // doesn't have to guess the browser's timezone.
            expires_at: data.expiry === 'custom' && data.custom_local ? new Date(data.custom_local).toISOString() : null,
        }))
        .post(route('contracts.signature-requests.store', props.contractId), {
            preserveScroll: true,
            onSuccess: () => (showSendModal.value = false),
        });
};

const cancelLink = () => {
    router.delete(route('contracts.signature-requests.cancel', props.contractId), {
        preserveScroll: true,
        onFinish: () => (showCancelModal.value = false),
    });
};

const copyLink = async () => {
    try {
        await navigator.clipboard.writeText(props.signing.new_link);
    } catch {
        // Older browsers / non-secure contexts: select the field so ⌘C works.
        document.getElementById('signing-link-field')?.select();
        document.execCommand?.('copy');
    }
    copied.value = true;
    setTimeout(() => (copied.value = false), 2000);
};

const shareLink = async () => {
    try {
        await navigator.share({
            title: `Charter Agreement ${props.reference}`,
            text: `Please review and sign your Premier Sky charter agreement ${props.reference}:`,
            url: props.signing.new_link,
        });
    } catch {
        // User dismissed the share sheet — nothing to do.
    }
};
</script>

<template>
    <div class="card p-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <h2 class="text-sm font-semibold text-gray-900">Online Signature</h2>
                <Badge :variant="signatureStatusVariant(signing.status)">{{ signatureStatusLabel(signing.status) }}</Badge>
            </div>

            <div v-if="!signing.locked" class="flex flex-wrap gap-2">
                <SecondaryButton v-if="signing.active" type="button" @click="showCancelModal = true">
                    Cancel link
                </SecondaryButton>
                <PrimaryButton type="button" @click="openSend">
                    <Send v-if="!signing.active" class="h-4 w-4" />
                    <Link2 v-else class="h-4 w-4" />
                    {{ signing.active ? 'New link' : 'Send for signature' }}
                </PrimaryButton>
            </div>
        </div>

        <!-- Fresh link: shown exactly once, right after creation. -->
        <div v-if="signing.new_link" class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-4">
            <p class="text-sm font-medium text-amber-900">Signing link — copy or share it now</p>
            <p class="mt-1 text-xs text-amber-800">
                For security only a fingerprint of this link is stored, so it won't be shown again. If you lose it,
                create a new link (the old one stops working).
            </p>
            <input
                id="signing-link-field"
                :value="signing.new_link"
                readonly
                class="mt-3 block w-full rounded-lg border-gray-300 bg-white font-mono text-xs text-gray-800"
                @focus="$event.target.select()"
            />
            <div class="mt-3 flex flex-wrap gap-2">
                <PrimaryButton type="button" @click="copyLink">
                    <Check v-if="copied" class="h-4 w-4" />
                    <Copy v-else class="h-4 w-4" />
                    {{ copied ? 'Copied' : 'Copy' }}
                </PrimaryButton>
                <SecondaryButton v-if="canShare" type="button" @click="shareLink">
                    <Share2 class="mr-2 h-4 w-4" />
                    Share
                </SecondaryButton>
            </div>
        </div>

        <!-- Active link details -->
        <dl v-if="signing.active" class="mt-4 grid grid-cols-1 gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
            <div class="flex justify-between gap-4 sm:block">
                <dt class="text-gray-500">Sent</dt>
                <dd class="text-gray-900">{{ signing.active.created_at }}</dd>
            </div>
            <div class="flex justify-between gap-4 sm:block">
                <dt class="text-gray-500">Expires</dt>
                <dd class="text-gray-900">{{ signing.active.expires_at }}</dd>
            </div>
            <div class="flex justify-between gap-4 sm:block">
                <dt class="text-gray-500">First opened</dt>
                <dd class="text-gray-900">{{ signing.active.first_viewed_at || 'Not yet' }}</dd>
            </div>
            <div v-if="signing.active.view_count > 0" class="flex justify-between gap-4 sm:block">
                <dt class="text-gray-500">Opened</dt>
                <dd class="text-gray-900">
                    {{ signing.active.view_count }} time{{ signing.active.view_count === 1 ? '' : 's' }}
                    (last {{ signing.active.last_viewed_at }})
                </dd>
            </div>
        </dl>

        <p v-if="!signing.active && !signing.signed" class="mt-3 text-sm text-gray-600">
            <template v-if="lastClosedText">{{ lastClosedText }} </template>
            Send the client a secure link to review and sign this contract online. Editing the contract after sending
            cancels the link.
        </p>

        <!-- Signed: audit trail -->
        <div v-if="signing.signed" class="mt-4 space-y-4">
            <div class="rounded-lg border border-gray-200 bg-white p-3">
                <img
                    :src="signing.signed.signature_url"
                    alt="Client signature"
                    class="mx-auto max-h-28 w-auto"
                />
            </div>
            <dl class="grid grid-cols-1 gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                <div>
                    <dt class="text-gray-500">Signed by</dt>
                    <dd class="font-medium text-gray-900">{{ signing.signed.signer_name }}</dd>
                </div>
                <div>
                    <dt class="text-gray-500">Signed at</dt>
                    <dd class="text-gray-900">
                        {{ signing.signed.signed_at }}
                        <span class="text-gray-500">({{ signing.signed.signed_at_utc }})</span>
                    </dd>
                </div>
                <div>
                    <dt class="text-gray-500">IP address</dt>
                    <dd class="font-mono text-gray-900">{{ signing.signed.ip || '—' }}</dd>
                </div>
                <div>
                    <dt class="text-gray-500">Document ID</dt>
                    <dd class="font-mono text-gray-900">{{ signing.signed.document_id }}</dd>
                </div>
                <div class="sm:col-span-2">
                    <dt class="text-gray-500">Browser / device</dt>
                    <dd class="break-words text-xs text-gray-700">{{ signing.signed.user_agent || '—' }}</dd>
                </div>
                <div class="sm:col-span-2">
                    <dt class="text-gray-500">Contract snapshot SHA-256</dt>
                    <dd class="break-all font-mono text-xs text-gray-700">{{ signing.signed.snapshot_hash }}</dd>
                </div>
                <div class="sm:col-span-2">
                    <dt class="text-gray-500">Signed PDF SHA-256</dt>
                    <dd class="break-all font-mono text-xs text-gray-700">{{ signing.signed.signed_pdf_hash }}</dd>
                </div>
            </dl>
        </div>

        <!-- Send / new link -->
        <Modal :show="showSendModal" max-width="md" @close="showSendModal = false">
            <form class="p-6" @submit.prevent="send">
                <h2 class="text-lg font-medium text-gray-900">
                    {{ signing.active ? 'Create a new signing link' : 'Send for signature' }}
                </h2>
                <p class="mt-1 text-sm text-gray-600">
                    <template v-if="signing.active">The current link will stop working immediately. </template>
                    The client sees a frozen copy of the contract as it is now.
                </p>

                <fieldset class="mt-4">
                    <legend class="text-sm font-medium text-gray-700">Link expires after</legend>
                    <div class="mt-2 grid grid-cols-2 gap-2">
                        <label
                            v-for="option in [...signing.expiry_presets.map(String), 'custom']"
                            :key="option"
                            class="flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-sm"
                            :class="form.expiry === option ? 'border-gray-900 bg-gray-50' : 'border-gray-200'"
                        >
                            <input v-model="form.expiry" type="radio" :value="option" class="text-gray-900 focus:ring-accent-500" />
                            {{ option === 'custom' ? 'Custom' : presetLabel(Number(option)) }}
                        </label>
                    </div>
                    <input
                        v-if="form.expiry === 'custom'"
                        v-model="form.custom_local"
                        type="datetime-local"
                        class="mt-3 block w-full rounded-lg border-gray-300 text-sm"
                    />
                    <InputError class="mt-2" :message="form.errors.expires_at || form.errors.expiry" />
                </fieldset>

                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton type="button" @click="showSendModal = false">Cancel</SecondaryButton>
                    <PrimaryButton :loading="form.processing">Create link</PrimaryButton>
                </div>
            </form>
        </Modal>

        <Modal :show="showCancelModal" max-width="md" @close="showCancelModal = false">
            <div class="p-6">
                <h2 class="text-lg font-medium text-gray-900">Cancel signing link?</h2>
                <p class="mt-1 text-sm text-gray-600">The client will no longer be able to open or sign it.</p>
                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton type="button" @click="showCancelModal = false">Keep link</SecondaryButton>
                    <DangerButton type="button" @click="cancelLink">Cancel link</DangerButton>
                </div>
            </div>
        </Modal>
    </div>
</template>
