<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { prepareImage } from '@/utils/prepareImage';
import { router } from '@inertiajs/vue3';
import { Camera, ImageIcon } from 'lucide-vue-next';
import { computed, onBeforeUnmount, ref } from 'vue';

const props = defineProps({
    aircraftSpeedReferenceId: { type: Number, required: true },
    // Which photo this is: 1 = exterior, 2 = cabin (same two slots a Tail has).
    slotNumber: { type: Number, required: true },
    title: { type: String, required: true },
    // Currently saved photo in this slot (large version), or null.
    photoUrl: { type: String, default: null },
});

const input = ref(null);

// A photo picked but not saved yet: the prepared JPEG File + a blob URL
// for the preview.
const pendingFile = ref(null);
const previewUrl = ref(null);

const preparing = ref(false);
const uploading = ref(false);
const progress = ref(0);
const localError = ref(null);
const confirmingDelete = ref(false);
const deleting = ref(false);

const shownUrl = computed(() => previewUrl.value ?? props.photoUrl);
const busy = computed(() => preparing.value || uploading.value || deleting.value);

const clearPending = () => {
    if (previewUrl.value) {
        URL.revokeObjectURL(previewUrl.value);
    }

    pendingFile.value = null;
    previewUrl.value = null;

    if (input.value) {
        input.value.value = '';
    }
};

onBeforeUnmount(clearPending);

const choose = () => input.value?.click();

const onFileChosen = async (event) => {
    const chosen = event.target.files?.[0];

    if (!chosen) {
        return;
    }

    localError.value = null;
    preparing.value = true;

    try {
        const prepared = await prepareImage(chosen);

        clearPending();
        pendingFile.value = prepared;
        previewUrl.value = URL.createObjectURL(prepared);
    } catch (e) {
        localError.value = e.message;
        clearPending();
    } finally {
        preparing.value = false;
    }
};

const save = () => {
    if (!pendingFile.value || uploading.value) {
        return;
    }

    localError.value = null;

    router.post(
        route('aircraft-speed-references.photo.store', props.aircraftSpeedReferenceId),
        { photo: pendingFile.value, slot: props.slotNumber },
        {
            forceFormData: true,
            preserveScroll: true,
            onStart: () => { uploading.value = true; progress.value = 0; },
            onProgress: (event) => { progress.value = event?.percentage ?? 0; },
            onSuccess: () => clearPending(),
            onError: (errors) => { localError.value = errors.photo ?? 'The photo couldn\'t be saved.'; },
            onFinish: () => { uploading.value = false; },
        },
    );
};

const remove = () => {
    deleting.value = true;

    router.delete(route('aircraft-speed-references.photo.destroy', { aircraft_speed_reference: props.aircraftSpeedReferenceId, slot: props.slotNumber }), {
        preserveScroll: true,
        onSuccess: () => { confirmingDelete.value = false; },
        onFinish: () => { deleting.value = false; },
    });
};
</script>

<template>
    <div>
        <h2 class="text-sm font-semibold text-gray-900">{{ title }}</h2>

        <!-- Preview / current photo -->
        <div class="relative mt-3 aspect-[16/10] w-full max-w-md overflow-hidden rounded-lg border border-gray-200 bg-gray-50">
            <img
                v-if="shownUrl"
                :src="shownUrl"
                alt="Aircraft photo"
                class="h-full w-full object-cover"
            />
            <div v-else class="flex h-full w-full flex-col items-center justify-center gap-2 text-gray-400">
                <ImageIcon class="h-10 w-10" />
                <span class="text-sm">No photo yet</span>
            </div>

            <div
                v-if="preparing || uploading"
                class="absolute inset-0 flex flex-col items-center justify-center gap-3 bg-white/80"
            >
                <svg class="h-6 w-6 animate-spin text-gray-700" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                    <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" class="opacity-25" />
                    <path fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" class="opacity-75" />
                </svg>
                <p class="text-sm font-medium text-gray-700">
                    {{ preparing ? 'Preparing photo…' : `Uploading… ${Math.round(progress)}%` }}
                </p>
                <div v-if="uploading" class="h-1.5 w-40 overflow-hidden rounded-full bg-gray-200">
                    <div class="h-full bg-accent-500 transition-all" :style="{ width: `${progress}%` }" />
                </div>
            </div>
        </div>

        <!-- accept="image/*" lets iOS offer Photo Library / Take Photo / Files
             and (unless the picker is told to keep HEIC) hand back a JPEG. -->
        <input
            ref="input"
            type="file"
            accept="image/*"
            class="sr-only"
            tabindex="-1"
            @change="onFileChosen"
        />

        <InputError class="mt-2" :message="localError" />

        <!-- Unsaved selection: confirm or discard -->
        <div v-if="pendingFile" class="mt-4 flex flex-wrap items-center gap-3">
            <PrimaryButton
                type="button"
                class="min-h-[44px] px-5"
                :loading="uploading"
                :disabled="preparing"
                @click="save"
            >
                Save photo
            </PrimaryButton>
            <SecondaryButton
                class="min-h-[44px] px-5"
                :disabled="uploading"
                @click="clearPending"
            >
                Cancel
            </SecondaryButton>
        </div>

        <div v-else class="mt-4 flex flex-wrap items-center gap-3">
            <SecondaryButton class="min-h-[44px] px-5" :disabled="busy" @click="choose">
                <Camera class="h-5 w-5" />
                {{ photoUrl ? 'Replace' : 'Add photo' }}
            </SecondaryButton>

            <button
                v-if="photoUrl"
                type="button"
                class="inline-flex min-h-[44px] items-center rounded-lg px-4 text-sm font-medium text-red-600 transition hover:bg-red-50 focus:outline-none focus:ring-2 focus:ring-red-500 disabled:opacity-50"
                :disabled="busy"
                @click="confirmingDelete = true"
            >
                Delete
            </button>
        </div>

        <Modal :show="confirmingDelete" max-width="md" @close="confirmingDelete = false">
            <div class="p-6">
                <h3 class="text-lg font-medium text-gray-900">Delete the {{ title.toLowerCase() }}?</h3>
                <p class="mt-1 text-sm text-gray-600">
                    The photo will be removed from this aircraft type. This can't be undone.
                </p>

                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton class="min-h-[44px]" @click="confirmingDelete = false">
                        Cancel
                    </SecondaryButton>
                    <DangerButton class="min-h-[44px]" :loading="deleting" @click="remove">
                        Delete
                    </DangerButton>
                </div>
            </div>
        </Modal>
    </div>
</template>
