<script setup>
import { computed } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { Bell } from 'lucide-vue-next';
import Dropdown from '@/Components/Dropdown.vue';

const page = usePage();
const notifications = computed(() => page.props.notifications ?? { unread_count: 0, recent: [] });

const describe = (n) => {
    if (n.data?.type === 'contract_signed') {
        return {
            title: `Contract ${n.data.reference_number} signed`,
            body: `${n.data.signer_name} · ${n.data.client_name}`,
        };
    }
    return { title: 'Notification', body: '' };
};

const timeAgo = (iso) => {
    const seconds = Math.round((Date.now() - new Date(iso).getTime()) / 1000);
    const rtf = new Intl.RelativeTimeFormat('en', { numeric: 'auto' });
    if (seconds < 60) return rtf.format(-seconds, 'second');
    if (seconds < 3600) return rtf.format(-Math.round(seconds / 60), 'minute');
    if (seconds < 86400) return rtf.format(-Math.round(seconds / 3600), 'hour');
    return rtf.format(-Math.round(seconds / 86400), 'day');
};

const open = (n) => router.post(route('notifications.read', n.id));
const markAllRead = () => router.post(route('notifications.read-all'), {}, { preserveScroll: true });
</script>

<template>
    <Dropdown align="right" width="72">
        <template #trigger>
            <button
                type="button"
                class="relative rounded-lg p-2 text-gray-500 hover:bg-gray-100 hover:text-gray-700 focus:outline-none focus:ring-2 focus:ring-accent-500"
            >
                <span class="sr-only">Notifications</span>
                <Bell class="h-5 w-5" />
                <span
                    v-if="notifications.unread_count > 0"
                    class="absolute -right-0.5 -top-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-red-600 px-1 text-[10px] font-semibold text-white"
                >
                    {{ notifications.unread_count > 9 ? '9+' : notifications.unread_count }}
                </span>
            </button>
        </template>

        <template #content>
            <div class="flex items-center justify-between border-b border-gray-100 px-4 py-2">
                <p class="text-sm font-medium text-gray-900">Notifications</p>
                <button
                    v-if="notifications.unread_count > 0"
                    type="button"
                    class="text-xs font-medium text-accent-600 hover:text-accent-700"
                    @click="markAllRead"
                >
                    Mark all read
                </button>
            </div>
            <p v-if="notifications.recent.length === 0" class="px-4 py-6 text-center text-sm text-gray-500">
                Nothing yet.
            </p>
            <button
                v-for="n in notifications.recent"
                :key="n.id"
                type="button"
                class="flex w-full items-start gap-3 px-4 py-3 text-left hover:bg-gray-50"
                @click="open(n)"
            >
                <span
                    class="mt-1.5 h-2 w-2 shrink-0 rounded-full"
                    :class="n.read ? 'bg-transparent' : 'bg-accent-500'"
                />
                <span class="min-w-0">
                    <span class="block text-sm font-medium text-gray-900">{{ describe(n).title }}</span>
                    <span class="block truncate text-xs text-gray-500">{{ describe(n).body }}</span>
                    <span class="block text-xs text-gray-400">{{ timeAgo(n.created_at) }}</span>
                </span>
            </button>
        </template>
    </Dropdown>
</template>
