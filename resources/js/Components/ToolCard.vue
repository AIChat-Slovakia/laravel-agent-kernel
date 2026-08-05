<script setup lang="ts">
import { computed, ref, watch, nextTick } from 'vue';
import { Loader2, Check, Key, ExternalLink } from 'lucide-vue-next';
import confetti from 'canvas-confetti';
import type { Tool } from '@/composables/useIntegrations';

interface Props {
    tool: Tool;
    connected?: boolean;
    connecting?: boolean;
    badge?: string;
    apiKeyOpen?: boolean;
    apiKeyError?: string;
}

const props = withDefaults(defineProps<Props>(), {
    connected: false,
    connecting: false,
    badge: undefined,
    apiKeyOpen: false,
    apiKeyError: undefined,
});

const emit = defineEmits<{
    connect: [tool: Tool];
    submitApiKey: [tool: Tool, apiKey: string];
    cancelApiKey: [tool: Tool];
}>();

const apiKeyValue = ref('');
const inputRef = ref<HTMLInputElement | null>(null);

const showCreditsAdded = ref(false);
const creditsEl = ref<HTMLElement | null>(null);
const actionLabel = computed(() => (props.tool.authType === 'api_key' || props.tool.oauthUrl ? 'Connect' : 'Add'));

watch(() => props.apiKeyOpen, (val) => {
    if (val) {
        apiKeyValue.value = '';
        nextTick(() => inputRef.value?.focus());
    }
});

watch(() => props.connected, (val, old) => {
    if (val && !old) {
        showCreditsAdded.value = true;
        setTimeout(() => (showCreditsAdded.value = false), 2000);
        nextTick(() => {
            if (creditsEl.value) {
                const rect = creditsEl.value.getBoundingClientRect();
                const x = (rect.left + rect.width / 2) / window.innerWidth;
                const y = (rect.top + rect.height / 2) / window.innerHeight;
                confetti({
                    particleCount: 40,
                    spread: 55,
                    startVelocity: 20,
                    gravity: 0.8,
                    scalar: 0.7,
                    origin: { x, y },
                    colors: ['#ec4899', '#fb923c', '#a855f7', '#000000', '#ffffff'],
                    ticks: 120,
                    disableForReducedMotion: true,
                });
            }
        });
    }
});

function handleSubmit() {
    if (apiKeyValue.value.trim()) {
        emit('submitApiKey', props.tool, apiKeyValue.value.trim());
    }
}

function handleCancel() {
    apiKeyValue.value = '';
    emit('cancelApiKey', props.tool);
}
</script>

<template>
    <div
        :class="[
            'group relative w-full text-left rounded-none border border-black/80 bg-white transition-all duration-200',
            connected
                ? 'shadow-[4px_4px_0_0_#000]'
                : 'hover:-translate-y-0.5 hover:shadow-[4px_4px_0_0_#000]',
        ]"
    >
        <button
            type="button"
            :disabled="connected || connecting || tool.comingSoon || apiKeyOpen"
            @click="!tool.comingSoon && emit('connect', tool)"
            class="w-full text-left cursor-pointer disabled:cursor-default focus:outline-none px-4 py-3.5"
        >
            <div class="flex items-center gap-3.5">
                <!-- Logo -->
                <div :class="[tool.iconBg || 'bg-white', 'h-9 w-9 shrink-0 flex items-center justify-center rounded-none border border-black/80 overflow-hidden']">
                    <img
                        v-if="tool.imageUrl"
                        :src="tool.imageUrl"
                        :alt="tool.name"
                        class="h-5 w-5 object-contain"
                    />
                    <svg
                        v-else-if="tool.svgPath"
                        viewBox="0 0 24 24"
                        class="h-5 w-5"
                        :fill="tool.svgColor"
                        xmlns="http://www.w3.org/2000/svg"
                        aria-hidden="true"
                    >
                        <path :d="tool.svgPath" />
                    </svg>
                    <span
                        v-else
                        class="text-[14px] font-bold"
                        :style="{ color: tool.svgColor }"
                    >{{ tool.initial }}</span>
                </div>

                <!-- Name + description -->
                <div class="flex-1 min-w-0">
                    <div class="flex items-center gap-2">
                        <h3 class="text-[15px] font-semibold leading-tight truncate" :class="tool.comingSoon ? 'text-[#6b7280]' : 'text-black'">{{ tool.name }}</h3>
                        <span v-if="tool.comingSoon" class="nb-tag shrink-0 opacity-60">Coming soon</span>
                        <span v-else-if="badge" class="nb-tag shrink-0">{{ badge }}</span>
                    </div>
                </div>

                <!-- Action / status -->
                <div class="shrink-0">
                    <span
                        v-if="connected"
                        ref="creditsEl"
                        class="inline-flex h-8 items-center justify-center gap-1.5 rounded-none border border-black bg-[#ec4899] px-3 text-[11px] font-semibold text-white"
                    >
                        <Check class="h-3.5 w-3.5 stroke-[3]" />
                        Added
                    </span>
                    <span
                        v-else
                        ref="creditsEl"
                        class="inline-flex h-8 min-w-[74px] items-center justify-center rounded-none border border-black bg-white px-3 text-[11px] font-semibold text-black transition-colors group-hover:bg-black group-hover:text-white"
                    >
                        <Loader2 v-if="connecting" class="h-3.5 w-3.5 animate-spin" />
                        <template v-else>{{ actionLabel }}</template>
                    </span>
                </div>
            </div>
        </button>

        <!-- API Key inline form -->
        <div v-if="apiKeyOpen && !connected" class="px-4 pb-3.5 space-y-2">
            <input
                ref="inputRef"
                v-model="apiKeyValue"
                type="password"
                placeholder="Enter API key..."
                class="nb-input w-full px-3 py-1.5 text-[13px]"
                style="--nb-shadow: 2px 2px 0 0 #000"
                @keyup.enter="handleSubmit"
                @keyup.escape="handleCancel"
            />
            <p v-if="apiKeyError" class="text-[11px] font-['JetBrains_Mono'] text-[#f87171]">{{ apiKeyError }}</p>
            <a
                v-if="tool.guideHelpUrl"
                :href="tool.guideHelpUrl"
                target="_blank"
                rel="noopener"
                class="inline-flex items-center gap-1 text-[11px] text-[#6b7280] underline hover:text-black"
            >
                <ExternalLink class="h-3 w-3" />
                View setup guide
            </a>
            <div class="flex gap-2">
                <button
                    @click="handleSubmit"
                    :disabled="connecting || !apiKeyValue.trim()"
                    class="inline-flex items-center justify-center gap-1 h-7 px-3 text-[11px] font-semibold rounded-none border border-black bg-black text-white hover:bg-[#fb923c] hover:text-black disabled:opacity-50 disabled:cursor-not-allowed transition-colors flex-1"
                >
                    <Loader2 v-if="connecting" class="h-3 w-3 animate-spin" />
                    <Key v-else class="h-3 w-3" />
                    Connect
                </button>
                <button
                    @click="handleCancel"
                    class="inline-flex items-center justify-center h-7 px-3 text-[11px] font-semibold rounded-none border border-black bg-white hover:bg-black hover:text-white transition-colors"
                >Cancel</button>
            </div>
        </div>
    </div>
</template>
