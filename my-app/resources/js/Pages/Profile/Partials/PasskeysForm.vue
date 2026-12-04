<script setup>
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import {
    describePasskeyError,
    guessDeviceName,
    passkeysSupported,
    registerPasskey,
} from '@/utils/passkeys';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import { Fingerprint, ScanFace, Trash2 } from 'lucide-vue-next';
import { onMounted, ref, watch } from 'vue';

const props = defineProps({
    passkeys: { type: Array, default: () => [] },
    passwordRecentlyConfirmed: { type: Boolean, default: false },
});

const supported = ref(true);
const deviceName = ref('');
const password = ref('');
const confirmed = ref(props.passwordRecentlyConfirmed);
const busy = ref(false);
const errors = ref({ password: '', alias: '', general: '' });
const success = ref('');
const confirmingRemoval = ref(null);
const removing = ref(null);

watch(
    () => props.passwordRecentlyConfirmed,
    (value) => (confirmed.value = value),
);

onMounted(() => {
    supported.value = passkeysSupported();
    deviceName.value = guessDeviceName();
});

const dateFormat = new Intl.DateTimeFormat('en-GB', {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
});
const formatDate = (iso) => (iso ? dateFormat.format(new Date(iso)) : '—');
const neverUsed = (key) =>
    !key.last_used_at ||
    Math.abs(new Date(key.last_used_at) - new Date(key.created_at)) < 5000;

const addDevice = async () => {
    errors.value = { password: '', alias: '', general: '' };
    success.value = '';

    const alias = deviceName.value.trim();
    if (!alias) {
        errors.value.alias = 'Give this device a name, e.g. "iPhone".';
        return;
    }

    busy.value = true;

    try {
        if (!confirmed.value) {
            if (!password.value) {
                errors.value.password = 'Enter your password to add a device.';
                return;
            }
            try {
                await axios.post(route('passkeys.confirm-password'), {
                    password: password.value,
                });
                confirmed.value = true;
                password.value = '';
            } catch (e) {
                const status = e.response?.status;
                errors.value.password =
                    status === 429
                        ? 'Too many attempts. Wait a minute and try again.'
                        : e.response?.data?.errors?.password?.[0] ??
                          'That password is incorrect.';
                return;
            }
        }

        const { success: ok, error } = await registerPasskey(alias);

        if (!ok) {
            const status = error?.statusCode ?? error?.status;
            if (status === 423) {
                // Password confirmation expired in the meantime.
                confirmed.value = false;
                errors.value.password = 'Please confirm your password again.';
                return;
            }
            errors.value.general =
                describePasskeyError(error, 'Could not add this device. Please try again.') ?? '';
            return;
        }

        success.value = `"${alias}" added. You can now sign in with Face ID / Touch ID.`;
        router.reload({ only: ['passkeys', 'passwordRecentlyConfirmed'] });
    } finally {
        busy.value = false;
    }
};

const remove = (key) => {
    removing.value = key.id;
    router.delete(route('passkeys.destroy'), {
        data: { id: key.id },
        preserveScroll: true,
        onFinish: () => {
            removing.value = null;
            confirmingRemoval.value = null;
        },
    });
};
</script>

<template>
    <section>
        <header>
            <h2 class="text-lg font-medium text-gray-900">
                Face ID &amp; passkeys
            </h2>
            <p class="mt-1 text-sm text-gray-600">
                Sign in with Face ID on your iPhone or Touch ID on your Mac
                instead of typing your password. Add each device once, from
                that device. Your password still works as a backup.
            </p>
        </header>

        <!-- Registered devices -->
        <ul
            v-if="passkeys.length"
            class="mt-6 divide-y divide-gray-100 rounded-xl border border-gray-200"
        >
            <li
                v-for="key in passkeys"
                :key="key.id"
                class="flex flex-wrap items-center gap-3 px-4 py-3"
            >
                <Fingerprint class="h-5 w-5 shrink-0 text-gray-400" aria-hidden="true" />
                <div class="min-w-0 flex-1">
                    <p class="truncate font-medium text-gray-900">
                        {{ key.alias }}
                    </p>
                    <p class="text-xs text-gray-500">
                        Added {{ formatDate(key.created_at) }}
                        <span aria-hidden="true">·</span>
                        <template v-if="neverUsed(key)">Not used yet</template>
                        <template v-else>Last used {{ formatDate(key.last_used_at) }}</template>
                    </p>
                </div>

                <div v-if="confirmingRemoval === key.id" class="flex gap-2">
                    <button
                        type="button"
                        class="min-h-[44px] rounded-lg border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50"
                        @click="confirmingRemoval = null"
                    >
                        Cancel
                    </button>
                    <button
                        type="button"
                        class="min-h-[44px] rounded-lg bg-red-600 px-4 text-sm font-medium text-white hover:bg-red-500 disabled:opacity-60"
                        :disabled="removing === key.id"
                        @click="remove(key)"
                    >
                        {{ removing === key.id ? 'Removing…' : 'Remove' }}
                    </button>
                </div>
                <button
                    v-else
                    type="button"
                    class="inline-flex min-h-[44px] min-w-[44px] items-center justify-center gap-1.5 rounded-lg px-3 text-sm font-medium text-red-600 hover:bg-red-50 focus:outline-none focus:ring-2 focus:ring-red-500"
                    :aria-label="`Remove ${key.alias}`"
                    @click="confirmingRemoval = key.id"
                >
                    <Trash2 class="h-4 w-4" aria-hidden="true" />
                    <span>Remove</span>
                </button>
            </li>
        </ul>
        <p v-else class="mt-6 rounded-xl border border-dashed border-gray-300 px-4 py-5 text-center text-sm text-gray-500">
            No devices yet.
        </p>

        <!-- Add this device -->
        <div v-if="!supported" class="mt-6 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800">
            This browser does not support passkeys. Open this page on your
            iPhone or in Safari/Chrome on your Mac to add a device.
        </div>

        <form v-else class="mt-6 space-y-4" @submit.prevent="addDevice">
            <div>
                <InputLabel for="passkey_alias" value="Device name" />
                <TextInput
                    id="passkey_alias"
                    v-model="deviceName"
                    type="text"
                    maxlength="60"
                    class="mt-1 block min-h-[44px] w-full"
                    placeholder="e.g. iPhone, MacBook"
                />
                <InputError :message="errors.alias" class="mt-2" />
            </div>

            <div v-if="!confirmed">
                <InputLabel for="passkey_password" value="Your password" />
                <TextInput
                    id="passkey_password"
                    v-model="password"
                    type="password"
                    class="mt-1 block min-h-[44px] w-full"
                    autocomplete="current-password"
                />
                <p class="mt-1 text-xs text-gray-500">
                    Required once before adding a device (valid for 3 hours).
                </p>
                <InputError :message="errors.password" class="mt-2" />
            </div>

            <InputError :message="errors.general" />
            <p v-if="success" class="text-sm font-medium text-green-700" role="status">
                {{ success }}
            </p>

            <button
                type="submit"
                class="flex min-h-[48px] w-full items-center justify-center gap-2 rounded-xl bg-gray-900 px-5 text-base font-semibold text-white shadow-sm hover:bg-gray-800 focus:outline-none focus:ring-2 focus:ring-accent-500 focus:ring-offset-2 active:scale-[0.98] disabled:cursor-wait disabled:opacity-70 sm:w-auto"
                :disabled="busy"
            >
                <ScanFace class="h-5 w-5" aria-hidden="true" />
                {{ busy ? 'Waiting for Face ID…' : 'Add this device' }}
            </button>
        </form>
    </section>
</template>
