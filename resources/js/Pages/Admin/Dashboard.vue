<!--
  Admin operator console. Lives inside the shared AuthenticatedLayout shell
  (sidebar + agent picker come from there). Three tabs:

    General        account state + the actions that change it
    Slack          post as the workspace bot
    Observability  per-agent health, tool calls, errors, sessions, settings

  Per-agent state belongs to Observability, which has its own picker — General
  carries no agent list, so the two tabs never show the same thing twice.

  Brutalist via the `.dash-*` kit. Copy is deliberately sparse — labels over
  sentences. The only prose left is the transfer confirmation, which is the one
  irreversible action here.
-->
<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Modal from '@/Components/Modal.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { ExternalLink, Users } from 'lucide-vue-next';

const props = defineProps({
    workspace: { type: Object, default: null },
    channels: { type: Array, default: () => [] },
    predefined_messages: { type: Array, default: () => [] },
    message_max_length: { type: Number, default: 4000 },
    credit_balance: { type: Number, default: 0 },
    credit_top_up_options: { type: Array, default: () => [] },
    subscription_active: { type: Boolean, default: false },
    transferable_agents: { type: Array, default: () => [] },
    onboarded: { type: Boolean, default: false },
    dashboard_url: { type: String, default: '/employees' },
    observability_agents: { type: Array, default: () => [] },
    horizon_url: { type: String, default: '' },
});

const TABS = [
    { id: 'general',       label: 'General' },
    { id: 'slack',         label: 'Slack' },
    { id: 'observability', label: 'Observability' },
];
const tab = ref('general');

const formatCredits = (value) => new Intl.NumberFormat().format(value ?? 0);

function responseErrorMessage(e, fallback) {
    const errors = e?.response?.data?.errors;
    if (errors && typeof errors === 'object') {
        const first = Object.values(errors)[0];
        if (Array.isArray(first) && first[0]) return first[0];
    }
    return e?.response?.data?.message || e?.message || fallback;
}

// --- credits ---------------------------------------------------------------
const creditBalance = ref(props.credit_balance);
const selectedTopUpAmount = ref(props.credit_top_up_options[0] ?? 1000);
const creditTopUpSending = ref(false);
const creditTopUpResult = ref(null);
const canTopUpCredits = computed(() => props.credit_top_up_options.includes(selectedTopUpAmount.value));

async function topUpCredits() {
    if (!canTopUpCredits.value || creditTopUpSending.value) return;
    creditTopUpSending.value = true;
    creditTopUpResult.value = null;
    try {
        const { data } = await window.axios.post(route('admin.credits.top-up'), { amount: selectedTopUpAmount.value });
        if (data?.ok) {
            creditBalance.value = data.balance;
            creditTopUpResult.value = { ok: true, message: `${formatCredits(data.amount)} added.` };
        } else {
            creditTopUpResult.value = { ok: false, error: data?.message || 'Failed to top up.' };
        }
    } catch (e) {
        creditTopUpResult.value = { ok: false, error: responseErrorMessage(e, 'Network error.') };
    } finally {
        creditTopUpSending.value = false;
    }
}

// --- subscription ----------------------------------------------------------
const subscriptionActive = ref(props.subscription_active);
const subscriptionSending = ref(false);
const subscriptionResult = ref(null);

async function startSubscription() {
    if (subscriptionSending.value) return;
    subscriptionSending.value = true;
    subscriptionResult.value = null;
    try {
        const { data } = await window.axios.post(route('admin.subscriptions.start'));
        if (data?.ok) {
            subscriptionActive.value = true;
            creditBalance.value = data.balance;
            subscriptionResult.value = { ok: true, message: 'Activated. No credits added.' };
        } else {
            subscriptionResult.value = { ok: false, error: data?.message || 'Failed to activate.' };
        }
    } catch (e) {
        subscriptionResult.value = { ok: false, error: responseErrorMessage(e, 'Network error.') };
    } finally {
        subscriptionSending.value = false;
    }
}

// --- onboarding ------------------------------------------------------------
// Flips onboarded_at and goes straight to the dashboard. Full page load, not an
// Inertia visit: EnsureOnboarded runs server-side, so the destination has to be
// requested fresh for the new flag to be read.
const onboardedNow = ref(props.onboarded);
const skipSending = ref(false);
const skipError = ref(null);

async function skipOnboarding() {
    if (skipSending.value) return;
    skipSending.value = true;
    skipError.value = null;
    try {
        const { data } = await window.axios.post(route('admin.onboarding.skip'));
        if (data?.ok) {
            window.location.href = data.redirect || props.dashboard_url;
            return;
        }
        skipError.value = data?.message || 'Failed to skip.';
    } catch (e) {
        skipError.value = responseErrorMessage(e, 'Network error.');
    } finally {
        skipSending.value = false;
    }
}

// --- ownership transfer ----------------------------------------------------
// Source is always one of the acting user's own agents (the server re-checks);
// the target is an arbitrary account, which is the point of the operation.
const selectedTransferAgent = ref(props.transferable_agents[0]?.id ?? '');
const transferEmail = ref('');
const transferDropIntegrations = ref(false);
const transferConfirming = ref(false);
const transferSending = ref(false);
const transferResult = ref(null);

const transferAgentName = computed(
    () => props.transferable_agents.find(a => a.id === selectedTransferAgent.value)?.name ?? '',
);
const canTransfer = computed(
    () => !!selectedTransferAgent.value && /^\S+@\S+\.\S+$/.test(transferEmail.value.trim()),
);

async function transferAgent() {
    if (!canTransfer.value || transferSending.value) return;
    transferSending.value = true;
    transferResult.value = null;
    try {
        const { data } = await window.axios.post(route('admin.agents.transfer'), {
            agent_id: selectedTransferAgent.value,
            email: transferEmail.value.trim(),
            drop_integrations: transferDropIntegrations.value,
        });
        if (data?.ok) {
            transferResult.value = {
                ok: true,
                message: `${data.agent_name} → ${data.to_email}`,
                steps: data.steps ?? [],
            };
            transferEmail.value = '';
            transferConfirming.value = false;
        } else {
            transferResult.value = { ok: false, error: data?.message || 'Transfer failed.' };
        }
    } catch (e) {
        transferResult.value = { ok: false, error: responseErrorMessage(e, 'Network error.') };
    } finally {
        transferSending.value = false;
    }
}

// --- observability ---------------------------------------------------------
// The admin API already served all of this (health, tool calls, errors,
// sessions, settings, integrations) — the standalone per-agent page never
// consumed any of it and rendered an empty-state card instead. This tab is the
// consumer. Everything is fetched per selected agent, lazily per section, so
// switching agents costs one small request rather than six.
const OBS_SECTIONS = [
    { id: 'tool_calls', label: 'Tool calls' },
    { id: 'errors',     label: 'Errors' },
    { id: 'sessions',   label: 'Sessions' },
    { id: 'settings',   label: 'Settings' },
];

const obsAgentId = ref(props.observability_agents[0]?.id ?? '');
const obsSection = ref('tool_calls');
const obsHealth = ref(null);
const obsData = ref({});          // keyed by section id
const obsLoading = ref(false);
const obsError = ref(null);
const obsDebugSaving = ref(false);

const obsAgent = computed(() => props.observability_agents.find(a => a.id === obsAgentId.value) ?? null);
const obsDebug = ref(props.observability_agents[0]?.debug_enabled ?? false);

const obsSectionRoute = {
    tool_calls: 'admin.employees.tool-calls',
    errors: 'admin.employees.errors',
    sessions: 'admin.employees.sessions',
    settings: 'admin.employees.settings',
};

async function loadObsHealth() {
    if (!obsAgentId.value) return;
    try {
        const { data } = await window.axios.get(route('admin.employees.health-summary', obsAgentId.value));
        obsHealth.value = data;
    } catch (e) {
        obsHealth.value = null;
        obsError.value = responseErrorMessage(e, 'Could not load health.');
    }
}

async function loadObsSection() {
    if (!obsAgentId.value) return;
    obsLoading.value = true;
    obsError.value = null;
    try {
        const { data } = await window.axios.get(route(obsSectionRoute[obsSection.value], obsAgentId.value));
        obsData.value = { ...obsData.value, [obsSection.value]: data };
    } catch (e) {
        obsError.value = responseErrorMessage(e, 'Could not load.');
    } finally {
        obsLoading.value = false;
    }
}

async function toggleObsDebug() {
    if (!obsAgentId.value || obsDebugSaving.value) return;
    obsDebugSaving.value = true;
    try {
        const { data } = await window.axios.post(
            route('admin.employees.debug-flag', obsAgentId.value),
            { enabled: !obsDebug.value },
        );
        obsDebug.value = !!data.debug_enabled;
    } catch (e) {
        obsError.value = responseErrorMessage(e, 'Could not toggle debug.');
    } finally {
        obsDebugSaving.value = false;
    }
}

// Selecting a different agent invalidates every cached section.
watch(obsAgentId, () => {
    obsData.value = {};
    obsHealth.value = null;
    obsError.value = null;
    obsDebug.value = obsAgent.value?.debug_enabled ?? false;
    loadObsHealth();
    loadObsSection();
});
watch(obsSection, () => {
    if (!obsData.value[obsSection.value]) loadObsSection();
});
// Only fetch once the tab is actually opened — the dashboard's first paint
// should not pay for six observability queries nobody asked for.
watch(tab, (value) => {
    if (value === 'observability' && obsHealth.value === null) {
        loadObsHealth();
        loadObsSection();
    }
});

const statusCodeColor = (code) => (code === null || code === undefined
    ? '#6b7280'
    : (code >= 400 ? '#dc2626' : '#16a34a'));

// --- slack -----------------------------------------------------------------
const slackChannelId = ref(props.channels[0]?.id ?? '');
const slackMessage = ref('');
const slackSending = ref(false);
const slackResult = ref(null);
const canSendSlack = computed(() =>
    !!props.workspace && !!slackChannelId.value
    && slackMessage.value.trim().length > 0
    && slackMessage.value.length <= props.message_max_length,
);
const predefinedLabels = {
    intro: 'Intro / capabilities',
    connect_more: 'Prompt to connect more integrations',
};
function fillPredefined(id) {
    const match = props.predefined_messages.find(m => m.id === id);
    if (match) slackMessage.value = match.text;
}
async function sendSlackMessage() {
    if (!canSendSlack.value || slackSending.value) return;
    slackSending.value = true;
    slackResult.value = null;
    try {
        const { data } = await window.axios.post(route('admin.slack.send'), {
            channel_id: slackChannelId.value,
            message: slackMessage.value,
        });
        if (data?.ok) {
            slackResult.value = { ok: true, channel_name: data.channel_name };
            slackMessage.value = '';
        } else {
            slackResult.value = { ok: false, error: data?.message || 'Failed to send message.' };
        }
    } catch (e) {
        slackResult.value = { ok: false, error: responseErrorMessage(e, 'Network error.') };
    } finally {
        slackSending.value = false;
    }
}
</script>

<template>
    <Head title="Admin" />

    <AuthenticatedLayout>
        <div class="p-6 sm:p-8">
            <header class="pb-5 flex items-center justify-between gap-4" style="border-bottom:1px solid #000;">
                <h1 class="dash-h1">Admin</h1>
                <Link
                    :href="route('admin.users')"
                    class="dash-btn dash-btn--solid inline-flex items-center gap-2 h-[52px] px-8 text-[14px]"
                >
                    <Users class="h-5 w-5" />Users
                </Link>
            </header>

            <!-- Tabs -->
            <div class="flex gap-2 mt-6 mb-6">
                <button
                    v-for="t in TABS" :key="t.id" @click="tab = t.id"
                    class="px-4 py-2 text-[12px] font-semibold uppercase tracking-[0.12em] font-['JetBrains_Mono'] transition-colors"
                    :style="tab === t.id ? { background:'#000', color:'#fff', border:'1px solid #000' } : { background:'#fff', color:'#000', border:'1px solid #000' }"
                >{{ t.label }}</button>
            </div>

            <!-- GENERAL -->
            <div v-if="tab === 'general'" class="space-y-6">
                <!-- One card, hairline-divided. The card already has a border, so
                     inner bordered boxes would double-frame every control; rules
                     between cells do the same job with a quarter of the ink.
                     Each value sits on the same line as the action that changes it. -->
                <section class="dash-card overflow-hidden">
                    <div class="grid sm:grid-cols-[178px_1fr]">
                        <!-- Subscription -->
                        <div class="dash-label flex items-center px-5 pt-4 sm:py-4 border-black sm:border-r">Subscription</div>
                        <div class="flex flex-wrap items-center gap-3 px-5 pb-4 sm:py-4 min-h-[36px]">
                            <span class="text-[22px] leading-none dash-display">{{ subscriptionActive ? 'Active' : 'None' }}</span>
                            <button
                                v-if="!subscriptionActive"
                                type="button" @click="startSubscription" :disabled="subscriptionSending"
                                class="dash-btn dash-btn--solid dash-btn--sm"
                            >{{ subscriptionSending ? 'Activating…' : 'Activate' }}</button>
                            <span v-if="subscriptionResult?.ok" class="text-[13px] text-green-600">{{ subscriptionResult.message }}</span>
                            <span v-else-if="subscriptionResult" class="text-[13px] text-red-500">{{ subscriptionResult.error }}</span>
                        </div>

                        <!-- Credits -->
                        <div class="dash-label flex items-center px-5 pt-4 sm:py-4 border-t border-black sm:border-r">Credits</div>
                        <div class="flex flex-wrap items-center gap-3 px-5 pb-4 sm:py-4 sm:border-t border-black">
                            <span class="text-[22px] leading-none dash-display">{{ formatCredits(creditBalance) }}</span>
                            <!-- .dash-select is width:100%, so it has to be
                                 pinned or it pushes the button onto its own row. -->
                            <select v-model.number="selectedTopUpAmount" class="dash-select dash-select--sm !w-[104px] shrink-0">
                                <option v-for="amount in credit_top_up_options" :key="amount" :value="amount">{{ formatCredits(amount) }}</option>
                            </select>
                            <button type="button" @click="topUpCredits" :disabled="!canTopUpCredits || creditTopUpSending" class="dash-btn dash-btn--solid dash-btn--sm">{{ creditTopUpSending ? 'Adding…' : 'Top up' }}</button>
                            <span v-if="creditTopUpResult?.ok" class="text-[13px] text-green-600">{{ creditTopUpResult.message }}</span>
                            <span v-else-if="creditTopUpResult" class="text-[13px] text-red-500">{{ creditTopUpResult.error }}</span>
                        </div>

                        <!-- Onboarding -->
                        <div class="dash-label flex items-center px-5 pt-4 sm:py-4 border-t border-black sm:border-r">Onboarding</div>
                        <div class="flex flex-wrap items-center gap-3 px-5 pb-4 sm:py-4 sm:border-t border-black">
                            <span class="text-[22px] leading-none dash-display">{{ onboardedNow ? 'Done' : 'Not done' }}</span>
                            <button
                                v-if="!onboardedNow"
                                type="button" @click="skipOnboarding" :disabled="skipSending"
                                class="dash-btn dash-btn--solid dash-btn--sm"
                            >{{ skipSending ? 'Skipping…' : 'Skip onboarding' }}</button>
                            <a v-else :href="dashboard_url" class="dash-btn dash-btn--ghost dash-btn--sm">Open dashboard</a>
                            <span v-if="skipError" class="text-[13px] text-red-500">{{ skipError }}</span>
                        </div>

                        <!-- Transfer -->
                        <div class="dash-label flex items-center px-5 pt-4 sm:py-4 border-t border-black sm:border-r">Transfer agent</div>
                        <div class="px-5 pb-4 sm:py-4 sm:border-t border-black">
                            <div v-if="transferable_agents.length === 0" class="text-[14px] text-[#555]">None transferable.</div>
                            <div v-else class="flex flex-wrap items-center gap-3">
                                <select v-model="selectedTransferAgent" class="dash-select dash-select--sm !w-[230px] shrink-0">
                                    <option v-for="agent in transferable_agents" :key="agent.id" :value="agent.id">{{ agent.name }} ({{ agent.status }})</option>
                                </select>
                                <input v-model="transferEmail" type="email" autocomplete="off" class="dash-input dash-input--sm !w-[210px] shrink-0" placeholder="new owner email" />
                                <button type="button" @click="transferConfirming = true" :disabled="!canTransfer || transferSending" class="dash-btn dash-btn--solid dash-btn--sm">Transfer</button>
                                <label class="flex items-center gap-2 text-[13px] text-[#555]">
                                    <input v-model="transferDropIntegrations" type="checkbox" />
                                    Drop integrations
                                </label>
                                <span v-if="transferResult?.ok" class="text-[13px] text-green-600">{{ transferResult.message }}</span>
                                <span v-else-if="transferResult" class="text-[13px] text-red-500">{{ transferResult.error }}</span>
                            </div>
                            <ul v-if="transferResult?.ok && transferResult.steps.length" class="mt-3 space-y-0.5 text-[12px] text-[#555] font-['JetBrains_Mono']">
                                <li v-for="(step, i) in transferResult.steps" :key="i">{{ step }}</li>
                            </ul>
                        </div>
                    </div>
                </section>

            </div>

            <!-- OBSERVABILITY -->
            <div v-else-if="tab === 'observability'" class="space-y-6">
                <div v-if="observability_agents.length === 0" class="dash-card p-5 text-[14px]">No agents to inspect.</div>

                <template v-else>
                    <section class="dash-card overflow-hidden">
                        <!-- Agent picker + health, same hairline table as General -->
                        <div class="grid sm:grid-cols-[178px_1fr]">
                            <div class="dash-label flex items-center px-5 pt-4 sm:py-4 border-black sm:border-r">Agent</div>
                            <div class="flex flex-wrap items-center gap-3 px-5 pb-4 sm:py-4">
                                <select v-model="obsAgentId" class="dash-select dash-select--sm !w-[280px] shrink-0">
                                    <option v-for="a in observability_agents" :key="a.id" :value="a.id">{{ a.name }} ({{ a.status }})</option>
                                </select>
                                <span class="text-[11px] text-[#888] font-['JetBrains_Mono']">{{ obsAgentId.substring(0, 8) }}</span>
                                <button type="button" @click="toggleObsDebug" :disabled="obsDebugSaving" class="dash-btn dash-btn--sm" :class="obsDebug ? 'dash-btn--solid' : 'dash-btn--ghost'">
                                    {{ obsDebug ? 'Debug on' : 'Debug off' }}
                                </button>
                                <a v-if="horizon_url" :href="horizon_url" target="_blank" rel="noopener" class="dash-btn dash-btn--ghost dash-btn--sm inline-flex items-center gap-1.5">
                                    Horizon<ExternalLink class="h-3 w-3" />
                                </a>
                            </div>

                            <div class="dash-label flex items-center px-5 pt-4 sm:py-4 border-t border-black sm:border-r">Health · 1h</div>
                            <div class="flex flex-wrap items-center gap-x-6 gap-y-2 px-5 pb-4 sm:py-4 sm:border-t border-black">
                                <template v-if="obsHealth">
                                    <span class="dash-pill" :style="{ color: obsHealth.status === 'ok' ? '#16a34a' : '#b45309' }">{{ obsHealth.status }}</span>
                                    <span class="text-[13px]"><b>{{ obsHealth.tool_call_count_1h }}</b> tool calls</span>
                                    <span class="text-[13px]"><b>{{ obsHealth.tool_failure_count_1h }}</b> failures</span>
                                    <span class="text-[13px]">
                                        success
                                        <b>{{ obsHealth.tool_success_rate_1h === null ? '—' : Math.round(obsHealth.tool_success_rate_1h * 100) + '%' }}</b>
                                    </span>
                                    <span class="text-[13px] text-[#555]">last: {{ obsHealth.last_tool || '—' }}</span>
                                    <span v-if="obsHealth.last_tool_error" class="text-[13px] text-red-500">{{ obsHealth.last_tool_error }}</span>
                                </template>
                                <span v-else class="text-[13px] text-[#888]">Loading…</span>
                            </div>
                        </div>
                    </section>

                    <!-- Section switcher -->
                    <div class="flex flex-wrap gap-2">
                        <button
                            v-for="s in OBS_SECTIONS" :key="s.id" @click="obsSection = s.id"
                            class="px-3 py-1.5 text-[11px] font-semibold uppercase tracking-[0.1em] font-['JetBrains_Mono'] transition-colors"
                            :style="obsSection === s.id ? { background:'#000', color:'#fff', border:'1px solid #000' } : { background:'#fff', color:'#000', border:'1px solid #000' }"
                        >{{ s.label }}</button>
                    </div>

                    <section class="dash-card overflow-hidden">
                        <p v-if="obsError" class="p-5 text-[13px] text-red-500">{{ obsError }}</p>
                        <p v-else-if="obsLoading" class="p-5 text-[13px] text-[#888]">Loading…</p>

                        <!-- Tool calls -->
                        <template v-else-if="obsSection === 'tool_calls'">
                            <p v-if="!(obsData.tool_calls?.tool_calls || []).length" class="p-5 text-[14px] text-[#555]">No tool calls recorded.</p>
                            <table v-else class="w-full text-[13px]">
                                <tbody>
                                    <tr v-for="(r, i) in obsData.tool_calls.tool_calls" :key="r.id" :class="i > 0 ? 'border-t border-black' : ''">
                                        <td class="px-5 py-2.5 font-['JetBrains_Mono'] whitespace-nowrap">{{ r.tool }}</td>
                                        <td class="px-3 py-2.5 font-bold whitespace-nowrap" :style="{ color: statusCodeColor(r.status_code) }">{{ r.status_code ?? '—' }}</td>
                                        <td class="px-3 py-2.5 text-[#555] whitespace-nowrap">{{ r.duration_ms }}ms</td>
                                        <td class="px-3 py-2.5 text-[#555] truncate max-w-[420px]">{{ r.error_message || r.target_url }}</td>
                                        <td class="px-5 py-2.5 text-[#888] whitespace-nowrap text-right">{{ r.created_at_human }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </template>

                        <!-- Errors -->
                        <template v-else-if="obsSection === 'errors'">
                            <p v-if="!(obsData.errors?.errors || []).length" class="p-5 text-[14px] text-[#555]">No errors recorded.</p>
                            <table v-else class="w-full text-[13px]">
                                <tbody>
                                    <tr v-for="(r, i) in obsData.errors.errors" :key="r.id" :class="i > 0 ? 'border-t border-black' : ''">
                                        <td class="px-5 py-2.5 font-['JetBrains_Mono'] whitespace-nowrap">{{ r.title }}</td>
                                        <td class="px-3 py-2.5 font-bold whitespace-nowrap text-red-600">{{ r.status_code ?? r.kind }}</td>
                                        <td class="px-3 py-2.5 text-[#555] truncate max-w-[520px]">{{ r.detail || '—' }}</td>
                                        <td class="px-5 py-2.5 text-[#888] whitespace-nowrap text-right">{{ r.created_at_human }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </template>

                        <!-- Sessions -->
                        <template v-else-if="obsSection === 'sessions'">
                            <p v-if="!(obsData.sessions?.sessions || []).length" class="p-5 text-[14px] text-[#555]">No sessions recorded.</p>
                            <table v-else class="w-full text-[13px]">
                                <tbody>
                                    <tr v-for="(r, i) in obsData.sessions.sessions" :key="r.session_id" :class="i > 0 ? 'border-t border-black' : ''">
                                        <td class="px-5 py-2.5 font-['JetBrains_Mono'] whitespace-nowrap">{{ r.session_id.substring(0, 12) }}</td>
                                        <td class="px-3 py-2.5 whitespace-nowrap"><b>{{ r.tool_call_count }}</b> calls</td>
                                        <td class="px-3 py-2.5 whitespace-nowrap" :class="r.failure_count > 0 ? 'text-red-600 font-bold' : 'text-[#555]'">{{ r.failure_count }} failed</td>
                                        <td class="px-3 py-2.5 text-[#555] whitespace-nowrap">{{ r.duration_seconds }}s</td>
                                        <td class="px-5 py-2.5 text-[#888] whitespace-nowrap text-right">{{ r.last_seen_at_human }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </template>

                        <!-- Settings -->
                        <template v-else-if="obsSection === 'settings'">
                            <div v-if="!obsData.settings" class="p-5 text-[14px] text-[#555]">No settings.</div>
                            <div v-else class="grid sm:grid-cols-[178px_1fr]">
                                <template v-for="(row, i) in [
                                    ['Model', obsData.settings.model],
                                    ['Owner', obsData.settings.user ? obsData.settings.user.email : '—'],
                                    ['Slack', obsData.settings.slack_connected ? (obsData.settings.slack_team || 'connected') : 'not connected'],
                                    ['Created', obsData.settings.created_at],
                                ]" :key="row[0]">
                                    <div class="dash-label flex items-center px-5 pt-4 sm:py-3" :class="[i > 0 ? 'border-t border-black' : '', 'sm:border-r border-black']">{{ row[0] }}</div>
                                    <div class="px-5 pb-4 sm:py-3 text-[13px] font-['JetBrains_Mono'] break-all" :class="i > 0 ? 'sm:border-t border-black' : ''">{{ row[1] || '—' }}</div>
                                </template>
                            </div>
                        </template>
                    </section>
                </template>
            </div>

            <!-- SLACK -->
            <section v-else-if="tab === 'slack'" class="dash-card p-6">
                <h2 class="dash-h2">Send as agent</h2>
                <div v-if="!workspace" class="mt-4 p-4 text-[14px]" style="border:1px solid #000;">
                    No connected Slack workspace.
                    <Link :href="route('employees.index')" class="underline">Connect one</Link>.
                </div>
                <template v-else>
                    <p class="mt-2 text-[13px] text-[#555]">From <b>{{ workspace.team_name }}</b></p>
                    <div v-if="channels.length === 0" class="mt-4 p-4 text-[14px]" style="border:1px solid #000;">
                        Bot is in no channels yet — invite it in Slack first.
                    </div>
                    <template v-else>
                        <label class="dash-label mt-4">Channel</label>
                        <select v-model="slackChannelId" class="dash-select">
                            <option v-for="ch in channels" :key="ch.id" :value="ch.id">#{{ ch.name }}</option>
                        </select>
                        <div v-if="predefined_messages.length > 0" class="mt-4">
                            <label class="dash-label">Quick fill</label>
                            <div class="flex flex-wrap gap-2">
                                <button v-for="m in predefined_messages" :key="m.id" type="button" @click="fillPredefined(m.id)" class="dash-btn dash-btn--ghost dash-btn--sm">{{ predefinedLabels[m.id] || m.id }}</button>
                            </div>
                        </div>
                        <label class="dash-label mt-4">Message</label>
                        <textarea v-model="slackMessage" rows="10" :maxlength="message_max_length" class="dash-textarea"></textarea>
                        <p class="mt-1 text-[12px] text-[#aaa] font-['JetBrains_Mono']">{{ slackMessage.length }} / {{ message_max_length }}</p>
                        <div class="mt-3 flex items-center gap-3">
                            <button @click="sendSlackMessage" :disabled="!canSendSlack || slackSending" class="dash-btn dash-btn--solid">{{ slackSending ? 'Sending…' : 'Send' }}</button>
                            <p v-if="slackResult?.ok" class="text-[13px] text-green-600">Sent to {{ slackResult.channel_name ? '#' + slackResult.channel_name : 'Slack' }}.</p>
                            <p v-else-if="slackResult && !slackResult.ok" class="text-[13px] text-red-500">{{ slackResult.error }}</p>
                        </div>
                    </template>
                </template>
            </section>

            <Modal :show="transferConfirming" @close="transferConfirming = false">
                <div class="p-6">
                    <h2 class="dash-h2">Transfer this agent?</h2>
                    <p class="dash-sub mt-1">
                        <b>{{ transferAgentName }}</b> and everything on it moves to <b>{{ transferEmail }}</b>. You lose access. Not undoable here.
                    </p>
                    <div class="mt-6 flex justify-end gap-3">
                        <button @click="transferConfirming = false" class="dash-btn dash-btn--ghost dash-btn--sm">Cancel</button>
                        <button @click="transferAgent" :disabled="transferSending" class="dash-btn dash-btn--solid dash-btn--sm">{{ transferSending ? 'Transferring…' : 'Transfer' }}</button>
                    </div>
                </div>
            </Modal>
        </div>
    </AuthenticatedLayout>
</template>
