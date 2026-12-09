<script setup>
import { Link } from '@inertiajs/vue3';

// Expects a Laravel paginator object serialized as-is (current_page,
// last_page, from, to, total, links, prev_page_url, next_page_url, ...).
const props = defineProps({
    meta: {
        type: Object,
        required: true,
    },
    // "quotes" -> "Showing 21–40 of 87 quotes". Without it, the original
    // "Showing 21 to 40 of 87 results".
    noun: {
        type: String,
        default: null,
    },
    // ‹ 1 2 3 … › with the page numbers on phones too (44px tap targets
    // there), instead of "Previous / Page 2 of 5 / Next".
    numbered: {
        type: Boolean,
        default: false,
    },
    // Show the "Showing …" line even when everything fits on one page.
    alwaysShow: {
        type: Boolean,
        default: false,
    },
});

// Laravel's own `links` array already includes "&laquo; Previous" and
// "Next &raquo;" entries at each end — drop them here since we render our
// own prev/next controls instead, so we're left with just the page numbers.
const pageLinks = () =>
    props.meta.links.slice(1, props.meta.links.length - 1);

const tapSize = 'min-h-[44px] min-w-[44px] sm:min-h-0 sm:min-w-[2.25rem]';
</script>

<template>
    <div
        v-if="meta.last_page > 1 || (alwaysShow && meta.total > 0)"
        class="card flex flex-col items-center justify-between gap-3 px-4 py-3 sm:flex-row sm:px-6"
    >
        <p v-if="noun" class="text-sm text-gray-600">
            Showing
            <span class="font-medium text-gray-900">{{ meta.from }}–{{ meta.to }}</span>
            of
            <span class="font-medium text-gray-900">{{ meta.total }}</span>
            {{ noun }}
        </p>
        <p v-else class="text-sm text-gray-600">
            Showing
            <span class="font-medium text-gray-900">{{ meta.from }}</span>
            to
            <span class="font-medium text-gray-900">{{ meta.to }}</span>
            of
            <span class="font-medium text-gray-900">{{ meta.total }}</span>
            results
        </p>

        <nav v-if="meta.last_page > 1" class="flex items-center gap-1" aria-label="Pagination">
            <Link
                :href="meta.prev_page_url ?? '#'"
                preserve-scroll
                preserve-state
                class="inline-flex items-center justify-center rounded-lg px-3 py-1.5 text-sm font-medium text-gray-600 transition duration-150 ease-in-out"
                :class="[
                    meta.prev_page_url ? 'hover:bg-gray-100' : 'pointer-events-none text-gray-300',
                    numbered ? tapSize : '',
                ]"
                :aria-label="numbered ? 'Previous page' : undefined"
                :aria-disabled="!meta.prev_page_url"
            >
                {{ numbered ? '‹' : 'Previous' }}
            </Link>

            <div class="items-center gap-1" :class="numbered ? 'flex' : 'hidden sm:flex'">
                <template v-for="(link, index) in pageLinks()" :key="index">
                    <span
                        v-if="link.url === null"
                        class="px-2 text-sm text-gray-400"
                        v-html="link.label"
                    />
                    <Link
                        v-else
                        :href="link.url"
                        preserve-scroll
                        preserve-state
                        class="inline-flex min-w-[2.25rem] items-center justify-center rounded-lg px-3 py-1.5 text-center text-sm font-medium transition duration-150 ease-in-out"
                        :class="[
                            link.active ? 'bg-accent-600 text-white' : 'text-gray-600 hover:bg-gray-100',
                            numbered ? tapSize : '',
                        ]"
                        :aria-current="link.active ? 'page' : undefined"
                        v-html="link.label"
                    />
                </template>
            </div>

            <p v-if="!numbered" class="px-2 text-sm text-gray-500 sm:hidden">
                Page {{ meta.current_page }} of {{ meta.last_page }}
            </p>

            <Link
                :href="meta.next_page_url ?? '#'"
                preserve-scroll
                preserve-state
                class="inline-flex items-center justify-center rounded-lg px-3 py-1.5 text-sm font-medium text-gray-600 transition duration-150 ease-in-out"
                :class="[
                    meta.next_page_url ? 'hover:bg-gray-100' : 'pointer-events-none text-gray-300',
                    numbered ? tapSize : '',
                ]"
                :aria-label="numbered ? 'Next page' : undefined"
                :aria-disabled="!meta.next_page_url"
            >
                {{ numbered ? '›' : 'Next' }}
            </Link>
        </nav>
    </div>
</template>
