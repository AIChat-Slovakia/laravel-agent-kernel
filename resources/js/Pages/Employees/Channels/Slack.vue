<script setup>
import { ref, onMounted, onUnmounted } from 'vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Loader2, ChevronLeft, Lock } from 'lucide-vue-next';

const props = defineProps({
    employee: { type: Object, required: true },
    connected: { type: Boolean, default: false },
    channels: { type: Array, default: () => [] },
    modes: { type: Array, default: () => ['off', 'mention', 'always'] },
});

// channelId => mode. Built from the server-merged list so reload is deterministic.
const form = useForm({
    channels: props.channels.reduce((acc, ch) => {
        acc[ch.id] = ch.mode;
        return acc;
    }, {}),
});

const modeLabel = (mode) => ({
    off: 'Off', mention: 'Mention', always: 'Always',
}[mode] ?? mode);

function setMode(channelId, mode) {
    form.channels[channelId] = mode;
}

function submit() {
    form.put(route('employees.channels.slack.update', props.employee.id), {
        preserveScroll: true,
    });
}

const isOnline = props.employee.status === 'online';

// Connect Slack: start the same Slack OAuth the Integrations page uses and go
// straight to Slack, rather than bouncing the user through the integrations
// index first. After authorizing, the callback returns to the integrations page
// with ?slack=connected.
const connecting = ref(false);
function connectSlack() {
    if (connecting.value) return;
    connecting.value = true;
    fetch(route('employees.integrations.redirect', { employee: props.employee.id, provider: 'slack' }), {
        headers: { Accept: 'application/json' },
    })
        .then((res) => res.json())
        .then((data) => { window.location.href = data.url; })
        .catch(() => { connecting.value = false; });
}

// Clear the stale spinner when the page is restored from bfcache
// (user redirected to Slack OAuth, then pressed browser back).
function handlePageShow(e) {
    if (e.persisted) connecting.value = false;
}
onMounted(() => window.addEventListener('pageshow', handlePageShow));
onUnmounted(() => window.removeEventListener('pageshow', handlePageShow));
</script>

<template>
    <Head :title="`Slack channels · ${employee.name}`" />

    <AuthenticatedLayout>
        <div class="p-6 sm:p-8">
            <form @submit.prevent="submit">

                <!-- Back link -->
                <Link
                    :href="route('employees.channels.index', employee.id)"
                    class="inline-flex items-center gap-1 text-[12px] text-[#555] hover:text-[#111] transition-colors mb-4 font-['JetBrains_Mono'] uppercase tracking-[0.1em]"
                >
                    <ChevronLeft class="h-3.5 w-3.5" />
                    Back to channels
                </Link>

                <!-- Header with save button -->
                <header class="mb-6 flex items-end justify-between gap-4 flex-wrap pb-5" style="border-bottom:1px solid #000;">
                    <div>
                        <h1 class="dash-h1">Slack channels</h1>
                        <p class="dash-sub mt-2">
                            Choose how {{ employee.name }} responds in each channel it belongs to.
                        </p>
                    </div>
                    <button
                        v-if="connected && channels.length"
                        type="submit"
                        :disabled="form.processing"
                        class="dash-btn dash-btn--solid shrink-0"
                    >
                        <Loader2 v-if="form.processing" class="h-3.5 w-3.5 animate-spin" />
                        {{ form.processing ? 'Saving…' : 'Save changes' }}
                    </button>
                </header>

                <!-- Offline banner -->
                <div v-if="connected && channels.length && !isOnline" class="dash-card--flat p-3 mb-6 text-[12px] text-[#92400e]" style="background:#fffbeb;">
                    This agent isn't online right now - saved changes will apply on the next provisioning.
                </div>

                <!-- Not connected -->
                <div v-if="!connected" class="dash-card p-6 text-center">
                    <p class="dash-h2">Slack isn't connected</p>
                    <p class="dash-sub mt-2 mb-4">Connect Slack to manage per-channel responses.</p>
                    <button
                        type="button"
                        :disabled="connecting"
                        class="dash-btn dash-btn--solid"
                        @click="connectSlack"
                    >
                        <Loader2 v-if="connecting" class="h-3.5 w-3.5 animate-spin" />
                        {{ connecting ? 'Connecting…' : 'Connect Slack' }}
                    </button>
                </div>

                <!-- Connected but no channels -->
                <div v-else-if="!channels.length" class="dash-card p-6 text-center">
                    <p class="dash-h2">No channels yet</p>
                    <p class="dash-sub mt-2">
                        The bot isn't a member of any channels. Invite it to a channel in Slack, then refresh this page.
                    </p>
                </div>

                <!-- Channel list -->
                <template v-else>
                    <section class="dash-card p-5 mb-4">
                        <div class="space-y-3">
                            <div
                                v-for="channel in channels"
                                :key="channel.id"
                                class="flex items-center justify-between gap-3 flex-wrap p-3"
                                style="border:1px solid #000;"
                            >
                                <span class="flex items-center gap-1.5 min-w-0 flex-1 text-[13px] font-bold font-['JetBrains_Mono']">
                                    <Lock v-if="channel.is_private" class="h-3 w-3 text-[#999] shrink-0" />
                                    <span class="truncate">#{{ channel.name }}</span>
                                </span>

                                <div
                                    class="inline-flex shrink-0"
                                    role="radiogroup"
                                    :aria-label="`#${channel.name} response mode`"
                                >
                                    <button
                                        v-for="(mode, idx) in modes"
                                        :key="mode"
                                        type="button"
                                        role="radio"
                                        :aria-checked="form.channels[channel.id] === mode"
                                        @click="setMode(channel.id, mode)"
                                        :class="[
                                            'px-4 py-1.5 text-[11px] uppercase tracking-[0.1em] font-[\'JetBrains_Mono\'] transition-colors border border-black',
                                            idx > 0 ? '-ml-px' : '',
                                            form.channels[channel.id] === mode
                                                ? 'bg-black text-white'
                                                : 'bg-white text-[#555] hover:bg-[#f0f0f0]'
                                        ]"
                                    >{{ modeLabel(mode) }}</button>
                                </div>
                            </div>
                        </div>
                    </section>

                    <!-- Legend -->
                    <p class="dash-sub px-1">
                        <span class="font-bold text-[#333]">Off</span> - never responds ·
                        <span class="font-bold text-[#333]">Mention</span> - only when @-mentioned (default) ·
                        <span class="font-bold text-[#333]">Always</span> - responds to every message
                    </p>
                </template>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
