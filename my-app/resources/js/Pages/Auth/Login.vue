<script setup>
import Checkbox from '@/Components/Checkbox.vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ScanFace } from 'lucide-vue-next';
import { onMounted, ref } from 'vue';
import {
    describePasskeyError,
    passkeysSupported,
    signInWithPasskey,
} from '@/utils/passkeys';

defineProps({
    canResetPassword: {
        type: Boolean,
    },
    status: {
        type: String,
    },
});

const form = useForm({
    email: '',
    password: '',
    remember: false,
});

// "Sign in with Face ID" -- shown only where the browser supports passkeys
// (decided after mount, so the server-rendered markup never flashes it).
const canUsePasskey = ref(false);
const passkeyBusy = ref(false);
const passkeyError = ref('');

onMounted(() => {
    canUsePasskey.value = passkeysSupported();
});

const passkeyLogin = async () => {
    passkeyBusy.value = true;
    passkeyError.value = '';

    const { success, data, error } = await signInWithPasskey();

    if (success) {
        // Full navigation (not an Inertia visit): the session id and CSRF
        // token were just regenerated, so start from a clean page load.
        window.location.assign(data?.redirect || route('dashboard'));
        return;
    }

    passkeyBusy.value = false;
    passkeyError.value =
        describePasskeyError(
            error,
            'Face ID sign-in failed. Try again, or use your email and password.',
        ) ?? '';
};

const submit = () => {
    form.post(route('login'), {
        onFinish: () => form.reset('password'),
    });
};
</script>

<template>
    <GuestLayout>
        <Head title="Log in" />

        <h1 class="text-xl font-semibold tracking-tight text-gray-900">
            Sign in
        </h1>
        <p class="mt-1 text-sm text-gray-500">
            Welcome back, enter your details below.
        </p>

        <div
            v-if="status"
            class="mt-6 rounded-lg bg-green-50 px-4 py-3 text-sm font-medium text-green-700"
        >
            {{ status }}
        </div>

        <div v-if="canUsePasskey" class="mt-6">
            <button
                type="button"
                class="flex min-h-[52px] w-full items-center justify-center gap-3 rounded-xl bg-gray-900 px-4 text-base font-semibold text-white shadow-sm transition hover:bg-gray-800 focus:outline-none focus:ring-2 focus:ring-accent-500 focus:ring-offset-2 active:scale-[0.98] disabled:cursor-wait disabled:opacity-70"
                :disabled="passkeyBusy"
                @click="passkeyLogin"
            >
                <svg
                    v-if="passkeyBusy"
                    class="h-5 w-5 animate-spin text-white/80"
                    viewBox="0 0 24 24"
                    fill="none"
                    aria-hidden="true"
                >
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" />
                </svg>
                <ScanFace v-else class="h-6 w-6" aria-hidden="true" />
                Sign in with Face ID
            </button>

            <p
                v-if="passkeyError"
                class="mt-2 text-sm text-red-600"
                role="alert"
            >
                {{ passkeyError }}
            </p>

            <div class="mt-6 flex items-center gap-3 text-xs uppercase tracking-wide text-gray-400">
                <span class="h-px flex-1 bg-gray-200" />
                or use your password
                <span class="h-px flex-1 bg-gray-200" />
            </div>
        </div>

        <form class="mt-6" @submit.prevent="submit">
            <div>
                <InputLabel for="email" value="Email" />

                <TextInput
                    id="email"
                    type="email"
                    class="mt-1 block w-full"
                    v-model="form.email"
                    required
                    autofocus
                    autocomplete="username"
                />

                <InputError class="mt-2" :message="form.errors.email" />
            </div>

            <div class="mt-4">
                <InputLabel for="password" value="Password" />

                <TextInput
                    id="password"
                    type="password"
                    class="mt-1 block w-full"
                    v-model="form.password"
                    required
                    autocomplete="current-password"
                />

                <InputError class="mt-2" :message="form.errors.password" />
            </div>

            <div class="mt-4 block">
                <label class="flex items-center">
                    <Checkbox name="remember" v-model:checked="form.remember" />
                    <span class="ms-2 text-sm text-gray-600"
                        >Remember me</span
                    >
                </label>
            </div>

            <div class="mt-6 flex items-center justify-end">
                <Link
                    v-if="canResetPassword"
                    :href="route('password.request')"
                    class="rounded-lg text-sm text-accent-600 hover:text-accent-700 focus:outline-none focus:ring-2 focus:ring-accent-500 focus:ring-offset-2"
                >
                    Forgot your password?
                </Link>

                <PrimaryButton
                    class="ms-4 min-h-[44px] px-5"
                    :loading="form.processing"
                >
                    Log in
                </PrimaryButton>
            </div>
        </form>
    </GuestLayout>
</template>
