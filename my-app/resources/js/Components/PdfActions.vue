<script setup>
/**
 * The one "Download" button for a PDF route (quote, contract, signed
 * contract). It opens the share sheet with the PDF file (on iPhone:
 * WhatsApp, Mail, Save to Files, AirDrop) and falls back to a normal
 * download where sharing files isn't supported. See utils/pdfShare.js for
 * why, and for how the iPhone home-screen app is handled. At least 44px tall.
 */
import { computed, ref } from 'vue';
import { Download, ExternalLink, Loader2 } from 'lucide-vue-next';
import { prefetchPdf, previewUrl, sharePdf } from '@/utils/pdfShare';

const props = defineProps({
    url: { type: String, required: true },
    label: { type: String, default: 'Download' },
    // Adds an "Open" link that shows the PDF inline, in a new window.
    preview: { type: Boolean, default: false },
    // Used only if the server's file name can't be read.
    filename: { type: String, default: 'Premier-Sky.pdf' },
    // Solid dark button instead of an outlined one.
    primary: { type: Boolean, default: false },
    // Small buttons for dense desktop tables (not touch: phones keep the
    // 44px default). Icon only, with a tooltip, below 1440px wide; icon +
    // label from 1440px. Extra row buttons can go in the default slot,
    // which receives the same `buttonClass` / `labelClass`.
    compact: { type: Boolean, default: false },
    // Touch action bar (phone cards): the buttons, slot ones included, share
    // the full width equally, 44px tall, icon + label side by side; on
    // narrow phones (under 390px: iPhone SE, mini) the label sits under the icon in small text.
    fill: { type: Boolean, default: false },
    // The PDF can't be made yet: the button stays in place (so rows line
    // up) but is disabled, with `disabledReason` as its tooltip.
    disabled: { type: Boolean, default: false },
    disabledReason: { type: String, default: '' },
});

const state = ref('idle'); // idle | loading | tap-again | failed

const buttonLabel = computed(() => ({
    loading: 'Preparing…',
    'tap-again': 'Tap again',
    failed: 'Try again',
}[state.value] ?? props.label));

const size = computed(() => {
    if (props.compact) return 'h-7 gap-1.5 rounded-md px-2 text-xs min-[1440px]:px-2.5';
    if (props.fill) {
        return 'min-h-[44px] min-w-0 flex-1 basis-0 gap-1.5 rounded-lg px-2 text-sm max-[389px]:flex-col max-[389px]:gap-0.5 max-[389px]:py-1 max-[389px]:text-[11px] max-[389px]:leading-tight';
    }

    return 'min-h-[44px] gap-2 rounded-lg px-4 text-sm';
});
const base = computed(() => `inline-flex items-center justify-center whitespace-nowrap font-medium transition focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-500 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50 disabled:hover:bg-white ${size.value}`);
const outline = computed(() => `${base.value} border border-gray-300 bg-white text-gray-900 hover:bg-gray-50`);
const solid = computed(() => `${base.value} border border-gray-900 bg-gray-900 text-white hover:bg-gray-800`);
const icon = computed(() => (props.compact ? 'h-3.5 w-3.5 shrink-0' : 'h-4 w-4 shrink-0'));
// Compact: label hidden (still read by screen readers) below 1440px.
const labelClass = computed(() => (props.compact ? 'sr-only min-[1440px]:not-sr-only' : ''));

const warm = () => prefetchPdf(props.url, props.filename).catch(() => {});

async function download() {
    if (props.disabled || state.value === 'loading') return;
    state.value = 'loading';
    const result = await sharePdf(props.url, props.filename);
    state.value = result === 'tap-again' ? 'tap-again' : result === 'failed' || result === 'gone' ? 'failed' : 'idle';
}
</script>

<template>
    <div class="flex items-center" :class="compact ? 'flex-nowrap gap-1.5' : fill ? 'w-full flex-wrap gap-2' : 'flex-wrap gap-2'">
        <!-- Buttons that go before Download, same classes as the default slot. -->
        <slot name="before" :button-class="outline" :label-class="labelClass" :icon-class="icon" />
        <button
            type="button"
            :class="primary || state === 'tap-again' ? solid : outline"
            :title="disabled ? disabledReason || undefined : compact ? (state === 'failed' ? 'Couldn\'t load the PDF. Try again.' : buttonLabel) : undefined"
            :aria-busy="state === 'loading'"
            :disabled="disabled"
            @touchstart.passive="disabled || warm()"
            @click="download"
        >
            <Loader2 v-if="state === 'loading'" :class="[icon, 'animate-spin']" aria-hidden="true" />
            <Download v-else :class="icon" aria-hidden="true" />
            <span :class="labelClass">{{ buttonLabel }}</span>
        </button>
        <a v-if="preview" :href="previewUrl(url)" target="_blank" rel="noopener" :class="outline" :title="compact ? 'Open in a new tab' : undefined">
            <ExternalLink :class="icon" aria-hidden="true" />
            <span :class="labelClass">Open</span>
        </a>
        <slot :button-class="outline" :label-class="labelClass" :icon-class="icon" />
        <p v-if="state === 'failed' && !compact" class="w-full text-xs text-red-600" role="alert">Couldn't load the PDF. Check your connection and try again.</p>
    </div>
</template>
