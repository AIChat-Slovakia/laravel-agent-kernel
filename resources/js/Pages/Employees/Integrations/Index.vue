<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import SettingsTabs from '@/Components/SettingsTabs.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref, computed, onMounted, onUnmounted } from 'vue';
import {
    ArrowLeft, Plug, Plus, Settings, Trash2, RefreshCw, Loader2, Check, ExternalLink, Key, ChevronDown, ChevronRight, Store, X, HelpCircle, Eye, Pencil
} from 'lucide-vue-next';
import { lookupTool, groupByCategory } from '@/composables/useIntegrations';
import Modal from '@/Components/Modal.vue';
import { Switch } from '@/Components/ui/switch';

const props = defineProps({
    employee: Object,
    integrations: Array,
    availableProviders: Array,
});

const connectingProvider = ref(null);
const searchQuery = ref('');

const form = useForm({
    provider: '',
    api_key: '',
});

const connectedProviders = computed(() =>
    props.integrations.map(i => i.provider)
);

const availableToConnect = computed(() =>
    props.availableProviders.filter(p => !connectedProviders.value.includes(p.value))
);

function matchesSearch(label, description) {
    const q = searchQuery.value.trim().toLowerCase();
    if (!q) return true;
    return (label || '').toLowerCase().includes(q)
        || (description || '').toLowerCase().includes(q);
}

const filteredConnected = computed(() =>
    props.integrations.filter(i => matchesSearch(i.provider_label, providerDescription(i.provider)))
);

const filteredAvailable = computed(() =>
    availableToConnect.value.filter(p => matchesSearch(p.label, p.description))
);

// Available connectors bucketed into collapsible category sections (their
// tool category, else "Other"), matching the reference layout. (ENG-564)
const availableGroups = computed(() =>
    groupByCategory(filteredAvailable.value, (p) => lookupTool(p.value)?.category || 'Other')
);

// Not-yet-shippable integrations, rendered as greyed "Coming soon" cards.
const COMING_SOON = [
    { id: 'claude', name: 'Claude', imageUrl: '/images/claude.svg', initial: 'C' },
];
const filteredComingSoon = computed(() => COMING_SOON.filter(c => matchesSearch(c.name, 'coming soon')));

// Collapsible sections (Connected + each category + Coming soon). Open by default;
// a key in the set is collapsed.
const collapsedSections = ref(new Set());
function toggleSection(key) {
    const next = new Set(collapsedSections.value);
    next.has(key) ? next.delete(key) : next.add(key);
    collapsedSections.value = next;
}
const isSectionOpen = (key) => !collapsedSections.value.has(key);

// The line under a connected row: the account name, else the status.
function connectedSubtitle(i) {
    return i.selected_property_name || i.external_account_name || statusLabel(i);
}

// Backend-side IntegrationProvider::description() for any provider value -
// availableProviders contains the full visible set (channel/platform-app
// excluded), so it doubles as a description lookup for connected rows.
function providerDescription(value) {
    return props.availableProviders.find(p => p.value === value)?.description ?? '';
}

function startConnect(provider) {
    if (provider.auth_type === 'shopify_app') {
        connectingProvider.value = provider.value;
        window.location.href = 'https://admin.shopify.com/apps/selzeeclaw';
        return;
    }
    if (provider.auth_type === 'oauth') {
        connectingProvider.value = provider.value;
        fetch(route('employees.integrations.redirect', {
            employee: props.employee.id,
            provider: provider.value,
        }), {
            headers: { 'Accept': 'application/json' },
        })
            .then(res => res.json())
            .then(data => { window.location.href = data.url; })
            .catch(() => { connectingProvider.value = null; });
        return;
    }
    connectingProvider.value = provider.value;
    form.provider = provider.value;
    form.api_key = '';
}

function cancelConnect() {
    connectingProvider.value = null;
    form.reset();
    form.clearErrors();
}

function submitApiKey() {
    form.post(route('employees.integrations.store', props.employee.id), {
        preserveScroll: true,
        onSuccess: () => {
            connectingProvider.value = null;
            form.reset();
        },
    });
}

function disconnect(integration) {
    if (!confirm(`Disconnect ${integration.provider_label}?`)) return;
    router.delete(route('employees.integrations.destroy', {
        employee: props.employee.id,
        integration: integration.id,
    }), { preserveScroll: true });
}

function refresh(integration) {
    router.post(route('employees.integrations.refresh', {
        employee: props.employee.id,
        integration: integration.id,
    }), {}, { preserveScroll: true });
}

// Modal state: store id (not the object) so the modal re-binds to the
// fresh integration after Inertia reloads from a toggle round-trip.
const detailsIntegrationId = ref(null);
const detailsIntegration = computed(
    () => props.integrations.find(i => i.id === detailsIntegrationId.value) || null
);

function openDetails(integration) {
    detailsIntegrationId.value = integration.id;
}

function closeDetails() {
    detailsIntegrationId.value = null;
    pickingPropertyFor.value = null;
}

function isActionEnabled(integration, action) {
    return !(integration.disabled_actions || []).includes(action);
}

function enabledActionCount(integration) {
    const total = (integration.available_actions || []).length;
    const disabled = (integration.disabled_actions || []).length;
    return total - disabled;
}

function toggleAction(integration, action, currentlyEnabled) {
    router.post(
        route('employees.integrations.actions.toggle', {
            employee: props.employee.id,
            integration: integration.id,
        }),
        { action, enabled: !currentlyEnabled },
        { preserveScroll: true, preserveState: true }
    );
}

function permissionFor(integration, action) {
    return (integration.action_permissions || {})[action] || 'read';
}

function writeActions(integration) {
    return Object.entries(integration.action_permissions || {})
        .filter(([, p]) => p === 'write')
        .map(([a]) => a);
}

function hasWriteActions(integration) {
    return writeActions(integration).length > 0;
}

function isReadOnly(integration) {
    const writes = writeActions(integration);
    if (writes.length === 0) return false;
    const disabled = new Set(integration.disabled_actions || []);
    return writes.every(a => disabled.has(a));
}

function toggleReadOnly(integration) {
    router.post(
        route('employees.integrations.actions.toggle-writes', {
            employee: props.employee.id,
            integration: integration.id,
        }),
        { read_only: !isReadOnly(integration) },
        { preserveScroll: true, preserveState: true }
    );
}

function statusBadge(integration) {
    if (integration.is_expired) return { label: 'Expired', bg: 'bg-red-50', text: 'text-red-700', dot: 'bg-red-500' };
    if (integration.status === 'error') return { label: 'Error', bg: 'bg-red-50', text: 'text-red-700', dot: 'bg-red-500' };
    if (integration.status === 'connected') return { label: 'Connected', bg: 'bg-emerald-50', text: 'text-emerald-700', dot: 'bg-emerald-500' };
    return { label: integration.status || 'Unknown', bg: 'bg-gray-50', text: 'text-gray-600', dot: 'bg-gray-400' };
}

// Brutalist status: label + dot color for the connected pill.
function statusDot(integration) {
    if (integration.is_expired || integration.status === 'error') return '#ef4444';
    if (integration.status === 'connected') return '#22c55e';
    return '#9ca3af';
}
function statusLabel(integration) {
    if (integration.is_expired) return 'Expired';
    if (integration.status === 'error') return 'Error';
    if (integration.status === 'connected') return 'Connected';
    return integration.status || 'Unknown';
}
// Healthy = connected and not expired. The connected cards only surface a
// status pill when something needs attention (Error/Expired); a healthy "Connected"
// pill is redundant under the "Connected" heading and just adds noise.
function isHealthy(integration) {
    return integration.status === 'connected' && !integration.is_expired;
}

// "What can this do?" help modal for not-yet-connected providers. Store the
// provider value (not the object) so it stays bound across Inertia reloads.
const helpProviderValue = ref(null);
const helpProvider = computed(
    () => props.availableProviders.find(p => p.value === helpProviderValue.value) || null
);
function openHelp(provider) {
    helpProviderValue.value = provider.value;
}
function closeHelp() {
    helpProviderValue.value = null;
}

// Property picker
const pickingPropertyFor = ref(null);
const loadingProperties = ref(false);
const properties = ref([]);
const propertyError = ref(null);

const providersWithPropertyPicker = ['ga4', 'google_search_console', 'meta_ads', 'tiktok_ads', 'bing_ads'];

function propertyLabel(provider) {
    if (provider === 'ga4') return 'Property';
    if (provider === 'meta_ads') return 'Ad Account';
    if (provider === 'tiktok_ads') return 'Advertiser';
    if (provider === 'bing_ads') return 'Account';
    return 'Site';
}

function needsPropertySelection(integration) {
    return providersWithPropertyPicker.includes(integration.provider) && !integration.selected_property_id;
}

async function loadProperties(integration) {
    pickingPropertyFor.value = integration.id;
    loadingProperties.value = true;
    propertyError.value = null;
    properties.value = [];

    try {
        const res = await fetch(route('employees.integrations.properties', {
            employee: props.employee.id,
            integration: integration.id,
        }), {
            headers: { 'Accept': 'application/json' },
        });
        const data = await res.json();
        if (data.error) {
            propertyError.value = data.error;
        } else {
            properties.value = data.properties || [];
        }
    } catch {
        propertyError.value = 'Failed to load properties.';
    } finally {
        loadingProperties.value = false;
    }
}

function selectProperty(integration, property) {
    router.post(route('employees.integrations.select-property', {
        employee: props.employee.id,
        integration: integration.id,
    }), {
        property_id: property.id,
        property_name: property.name,
    }, {
        preserveScroll: true,
        onSuccess: () => {
            pickingPropertyFor.value = null;
            properties.value = [];
        },
    });
}

// Auto-select property when only one is available
const autoSelecting = ref(new Set());

async function autoSelectIfSingleProperty(integration) {
    if (!needsPropertySelection(integration)) return;
    if (autoSelecting.value.has(integration.id)) return;

    autoSelecting.value = new Set([...autoSelecting.value, integration.id]);

    try {
        const res = await fetch(route('employees.integrations.properties', {
            employee: props.employee.id,
            integration: integration.id,
        }), {
            headers: { 'Accept': 'application/json' },
        });
        const data = await res.json();

        if (data.properties && data.properties.length === 1 && !pickingPropertyFor.value) {
            router.post(route('employees.integrations.select-property', {
                employee: props.employee.id,
                integration: integration.id,
            }), {
                property_id: data.properties[0].id,
                property_name: data.properties[0].name,
            }, { preserveScroll: true });
        }
    } catch {
        // Silently fail - user can still manually select
    } finally {
        const next = new Set(autoSelecting.value);
        next.delete(integration.id);
        autoSelecting.value = next;
    }
}

// Outlook shared-mailbox picker. The agent always operates on exactly one mailbox:
// the connected user's own inbox by default, or a single shared inbox the user
// nominates here (validated server-side against their delegate access).
const editingMailboxFor = ref(null);
const mailboxForm = useForm({ mailbox: '' });

function startEditMailbox(integration) {
    mailboxForm.mailbox = integration.selected_mailbox || '';
    mailboxForm.clearErrors();
    editingMailboxFor.value = integration.id;
}

function submitMailbox(integration, mailbox) {
    mailboxForm.mailbox = mailbox ?? mailboxForm.mailbox;
    mailboxForm.post(route('employees.integrations.select-mailbox', {
        employee: props.employee.id,
        integration: integration.id,
    }), {
        preserveScroll: true,
        onSuccess: () => { editingMailboxFor.value = null; },
    });
}

// Clear the stale provider spinner when the page is restored from bfcache
// (user redirected to an OAuth provider / Shopify admin, then pressed browser back).
function handlePageShow(e) {
    if (e.persisted) connectingProvider.value = null;
}

onMounted(() => {
    window.addEventListener('pageshow', handlePageShow);
    props.integrations
        .filter(i => needsPropertySelection(i))
        .forEach(i => autoSelectIfSingleProperty(i));
});

onUnmounted(() => window.removeEventListener('pageshow', handlePageShow));
</script>

<template>
    <Head :title="`${employee.name} - Connectors`" />

    <AuthenticatedLayout>
        <div class="p-6 sm:p-8">

            <!-- Header - shared Settings hub chrome (Connectors lives in Settings now). -->
            <header class="pb-5" style="border-bottom:1px solid #e5e7eb;">
                <h1 class="dash-h1">Settings</h1>
                <p class="dash-sub mt-2 max-w-2xl">Manage your account, billing, and usage.</p>
            </header>
            <div class="mt-6">
                <SettingsTabs active="connectors" :usage-employee-id="employee.id" />
            </div>
            <p class="dash-sub max-w-2xl">Connect {{ employee.name }} to your essential platforms so it can pull context, update records, and act across your team's tools.</p>

            <!-- Search -->
            <div class="relative mt-4 mb-6">
                <input
                    v-model="searchQuery"
                    type="text"
                    placeholder="Search connectors…"
                    aria-label="Search connectors"
                    class="dash-input"
                />
            </div>

            <!-- Coming soon - greyed, not connectable yet. -->
            <section v-if="filteredComingSoon.length" class="mb-8">
                <button type="button" class="conn-head" @click="toggleSection('coming-soon')">
                    Coming soon <ChevronDown class="conn-chev" :class="{ 'conn-chev--closed': !isSectionOpen('coming-soon') }" />
                </button>
                <div v-if="isSectionOpen('coming-soon')" class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <div v-for="c in filteredComingSoon" :key="c.id" class="conn-card conn-card--soon">
                        <span class="conn-ico conn-ico--soon">
                            <img v-if="c.imageUrl" :src="c.imageUrl" :alt="c.name" class="h-7 w-7 object-contain" />
                            <template v-else>{{ c.initial }}</template>
                        </span>
                        <span class="flex-1 min-w-0 font-bold text-[15px] text-[#9ca3af] truncate">{{ c.name }}</span>
                        <span class="conn-soon-pill shrink-0">Coming soon</span>
                    </div>
                </div>
            </section>

            <!-- Connected -->
            <section v-if="filteredConnected.length" class="mb-8">
                <button type="button" class="conn-head" @click="toggleSection('connected')">
                    Connected <ChevronDown class="conn-chev" :class="{ 'conn-chev--closed': !isSectionOpen('connected') }" />
                </button>
                <div v-if="isSectionOpen('connected')" class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <button
                        v-for="integration in filteredConnected"
                        :key="integration.id"
                        type="button"
                        class="conn-card w-full text-left"
                        @click="openDetails(integration)"
                    >
                        <span class="conn-ico">
                            <img v-if="lookupTool(integration.provider)?.imageUrl" :src="lookupTool(integration.provider).imageUrl" :alt="integration.provider_label" class="h-7 w-7 object-contain" />
                            <svg v-else-if="lookupTool(integration.provider)?.svgPath" viewBox="0 0 24 24" class="h-6 w-6" :fill="lookupTool(integration.provider).svgColor" aria-hidden="true"><path :d="lookupTool(integration.provider).svgPath" /></svg>
                            <span v-else-if="lookupTool(integration.provider)" class="text-[15px] font-bold" :style="{ color: lookupTool(integration.provider).svgColor }">{{ lookupTool(integration.provider).initial }}</span>
                            <Plug v-else class="h-4 w-4 text-[#666]" />
                        </span>
                        <span class="flex-1 min-w-0">
                            <span class="block font-bold text-[15px] truncate">{{ integration.provider_label }}</span>
                            <span class="flex items-center gap-1.5 text-[12px] text-[#6b7280] mt-0.5">
                                <span class="dash-dot" :style="{ background: statusDot(integration) }" />{{ connectedSubtitle(integration) }}
                            </span>
                        </span>
                        <ChevronRight class="h-4 w-4 text-[#9ca3af] shrink-0" />
                    </button>
                </div>
            </section>

            <!-- Available - grouped into collapsible category sections -->
            <template v-if="filteredAvailable.length">
                <section v-for="group in availableGroups" :key="group.category" class="mb-8">
                    <button type="button" class="conn-head" @click="toggleSection(group.category)">
                        {{ group.category }} <ChevronDown class="conn-chev" :class="{ 'conn-chev--closed': !isSectionOpen(group.category) }" />
                    </button>
                    <div v-if="isSectionOpen(group.category)" class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div v-for="provider in group.items" :key="provider.value" class="conn-card conn-card--stack group/card">
                            <div class="flex items-center gap-3">
                                <span class="conn-ico">
                                    <img v-if="lookupTool(provider.value)?.imageUrl" :src="lookupTool(provider.value).imageUrl" :alt="provider.label" class="h-7 w-7 object-contain" />
                                    <svg v-else-if="lookupTool(provider.value)?.svgPath" viewBox="0 0 24 24" class="h-6 w-6" :fill="lookupTool(provider.value).svgColor" aria-hidden="true"><path :d="lookupTool(provider.value).svgPath" /></svg>
                                    <span v-else-if="lookupTool(provider.value)" class="text-[15px] font-bold" :style="{ color: lookupTool(provider.value).svgColor }">{{ lookupTool(provider.value).initial }}</span>
                                    <Plug v-else class="h-4 w-4" :class="provider.icon_class" />
                                </span>
                                <span class="flex-1 min-w-0 font-bold text-[15px] truncate">{{ provider.label }}</span>

                                <!-- Click to open the "what can it do?" modal. No hover tooltip - the click is the affordance. -->
                                <button type="button" @click="openHelp(provider)" :aria-label="`What can ${provider.label} do?`" class="conn-help shrink-0">
                                    <HelpCircle class="h-[18px] w-[18px]" />
                                </button>

                                <button
                                    v-if="!(connectingProvider === provider.value && provider.auth_type === 'api_key')"
                                    @click="startConnect(provider)"
                                    :disabled="connectingProvider === provider.value && provider.auth_type !== 'api_key'"
                                    class="conn-connect shrink-0"
                                >
                                    <Loader2 v-if="connectingProvider === provider.value && provider.auth_type !== 'api_key'" class="h-3.5 w-3.5 animate-spin" />
                                    <Plus v-else class="h-4 w-4" />
                                    {{ connectingProvider === provider.value && provider.auth_type !== 'api_key' ? 'Redirecting…' : 'Connect' }}
                                </button>
                            </div>

                            <!-- API Key inline form -->
                            <div v-if="connectingProvider === provider.value && provider.auth_type === 'api_key'" class="mt-3 space-y-2">
                                <input
                                    v-model="form.api_key"
                                    type="password"
                                    placeholder="Enter API key..."
                                    class="dash-input !h-9"
                                    @keyup.enter="submitApiKey"
                                    @keyup.escape="cancelConnect"
                                />
                                <p v-if="form.errors.api_key" class="text-[11px] text-red-500">{{ form.errors.api_key }}</p>
                                <p v-if="form.errors.provider" class="text-[11px] text-red-500">{{ form.errors.provider }}</p>
                                <a
                                    v-if="provider.value === 'judgeme'"
                                    href="/help/connect-judgeme"
                                    target="_blank"
                                    rel="noopener"
                                    class="inline-flex items-center gap-1 text-[11px] text-[#888] underline hover:text-[#111]"
                                >
                                    <ExternalLink class="h-3 w-3" />
                                    View setup guide
                                </a>
                                <div class="flex gap-2">
                                    <button
                                        @click="submitApiKey"
                                        :disabled="form.processing || !form.api_key"
                                        class="dash-btn dash-btn--accent dash-btn--sm flex-1"
                                    >
                                        <Loader2 v-if="form.processing" class="h-3.5 w-3.5 animate-spin" />
                                        <Check v-else class="h-3.5 w-3.5" />
                                        Connect
                                    </button>
                                    <button @click="cancelConnect" class="dash-btn dash-btn--ghost dash-btn--sm">Cancel</button>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>
            </template>
            <div v-else-if="!filteredConnected.length" class="dash-card p-10 text-center">
                <Plug class="h-8 w-8 text-[#ccc] mx-auto mb-3" />
                <p class="dash-sub">
                    {{ searchQuery.trim() ? `No connectors match "${searchQuery}"` : 'All connectors connected' }}
                </p>
            </div>

        </div>

        <!-- Integration details modal -->
        <Modal :show="!!detailsIntegration" max-width="lg" @close="closeDetails">
            <div v-if="detailsIntegration" class="p-6 bg-white rounded-[14px]" style="border:1px solid #e5e7eb; box-shadow:0 20px 50px rgba(0,0,0,0.25);">
                <!-- Header -->
                <div class="flex items-start gap-4 mb-5">
                    <div
                        :class="[
                            lookupTool(detailsIntegration.provider)?.iconBg || 'bg-[#f5f5f5]',
                            'h-10 w-10 flex items-center justify-center shrink-0 overflow-hidden'
                        ]"
                        style="border:1px solid #e6e6e6;"
                    >
                        <img
                            v-if="lookupTool(detailsIntegration.provider)?.imageUrl"
                            :src="lookupTool(detailsIntegration.provider).imageUrl"
                            :alt="detailsIntegration.provider_label"
                            class="h-5 w-5 object-contain"
                        />
                        <svg
                            v-else-if="lookupTool(detailsIntegration.provider)?.svgPath"
                            viewBox="0 0 24 24"
                            class="h-5 w-5"
                            :fill="lookupTool(detailsIntegration.provider).svgColor"
                            xmlns="http://www.w3.org/2000/svg"
                            aria-hidden="true"
                        >
                            <path :d="lookupTool(detailsIntegration.provider).svgPath" />
                        </svg>
                        <span
                            v-else-if="lookupTool(detailsIntegration.provider)"
                            class="text-[14px] font-bold"
                            :style="{ color: lookupTool(detailsIntegration.provider).svgColor }"
                        >{{ lookupTool(detailsIntegration.provider).initial }}</span>
                        <Plug v-else class="h-4 w-4 text-[#666]" />
                    </div>
                    <div class="flex-1 min-w-0">
                        <h3 class="dash-h2">{{ detailsIntegration.provider_label }}</h3>
                        <span class="dash-pill mt-1.5">
                            <span class="dash-dot" :style="{ background: statusDot(detailsIntegration) }"></span>
                            {{ statusLabel(detailsIntegration) }}
                        </span>
                    </div>
                    <button
                        @click="closeDetails"
                        aria-label="Close"
                        class="shrink-0 h-8 w-8 inline-flex items-center justify-center text-[#111] hover:bg-black hover:text-white transition-colors duration-150"
                        style="border:1px solid #e6e6e6;"
                    >
                        <X class="h-4 w-4" />
                    </button>
                </div>

                <div class="space-y-5">
                    <!-- Account -->
                    <div>
                        <p class="dash-label">Account</p>
                        <p class="text-[13px] text-[#111]">
                            <span v-if="detailsIntegration.selected_property_name">
                                {{ detailsIntegration.selected_property_name }}
                                <span v-if="detailsIntegration.selected_property_id" class=" text-[#888]"> &middot; {{ detailsIntegration.selected_property_id }}</span>
                            </span>
                            <span v-else-if="detailsIntegration.external_account_name">{{ detailsIntegration.external_account_name }}</span>
                            <span v-else class="text-[#888]">Not yet selected</span>
                            <span v-if="detailsIntegration.masked_credential && detailsIntegration.auth_type === 'api_key'" class="text-[#888]">
                                <span v-if="detailsIntegration.selected_property_name || detailsIntegration.external_account_name"> &middot; </span>
                                <span class="">{{ detailsIntegration.masked_credential }}</span>
                            </span>
                        </p>

                        <!-- Property picker prompt -->
                        <div v-if="needsPropertySelection(detailsIntegration) && pickingPropertyFor !== detailsIntegration.id" class="mt-2">
                            <div v-if="autoSelecting.has(detailsIntegration.id)" class="flex items-center gap-2 text-[12px] text-[#888]">
                                <Loader2 class="h-3 w-3 animate-spin" /> Checking {{ propertyLabel(detailsIntegration.provider).toLowerCase() }}s...
                            </div>
                            <button
                                v-else
                                @click="loadProperties(detailsIntegration)"
                                class="dash-btn dash-btn--solid dash-btn--sm"
                            >
                                <ChevronDown class="h-3.5 w-3.5" /> Select {{ propertyLabel(detailsIntegration.provider) }}
                            </button>
                        </div>

                        <!-- Property list -->
                        <div v-if="pickingPropertyFor === detailsIntegration.id" class="mt-2">
                            <div v-if="loadingProperties" class="flex items-center gap-2 text-[12px] text-[#888]">
                                <Loader2 class="h-3 w-3 animate-spin" /> Loading properties...
                            </div>
                            <div v-else-if="propertyError" class="text-[12px] text-red-500">{{ propertyError }}</div>
                            <div v-else-if="properties.length" class="space-y-2 max-h-56 overflow-y-auto">
                                <button
                                    v-for="prop in properties"
                                    :key="prop.id"
                                    @click="selectProperty(detailsIntegration, prop)"
                                    class="w-full text-left px-3 py-2 bg-white hover:bg-black hover:text-white transition-colors duration-150 group/prop"
                                    style="border:1px solid #e6e6e6;"
                                >
                                    <p class="text-[13px] font-semibold">{{ prop.name }}</p>
                                    <p class="text-[11px] text-[#888] group-hover/prop:text-[#ccc]">{{ prop.account }} &middot; {{ prop.id }}</p>
                                </button>
                            </div>
                            <p v-else class="text-[12px] text-[#888]">No {{ propertyLabel(detailsIntegration.provider).toLowerCase() + 's' }} found for this account.</p>
                            <button
                                @click="pickingPropertyFor = null"
                                class="mt-2 text-[11px] text-[#888] hover:text-[#111] uppercase tracking-[0.12em]"
                            >Cancel</button>
                        </div>

                        <!-- Change property (already selected) -->
                        <button
                            v-if="detailsIntegration.selected_property_id && providersWithPropertyPicker.includes(detailsIntegration.provider) && pickingPropertyFor !== detailsIntegration.id"
                            @click="loadProperties(detailsIntegration)"
                            class="mt-2 text-[11px] text-[#888] hover:text-[#111] transition-colors uppercase tracking-[0.12em]"
                        >Change {{ propertyLabel(detailsIntegration.provider).toLowerCase() }}</button>
                    </div>

                    <!-- Outlook mailbox picker -->
                    <div v-if="detailsIntegration.provider === 'outlook'">
                        <p class="dash-label">Mailbox</p>
                        <p class="text-[13px] text-[#111]">
                            <span v-if="detailsIntegration.selected_mailbox" class="">{{ detailsIntegration.selected_mailbox }}</span>
                            <span v-else>Your own inbox<span class="text-[#888]"> (default)</span></span>
                        </p>

                        <!-- Connection predates shared-mailbox support → must reconnect -->
                        <p
                            v-if="!detailsIntegration.supports_shared_mailbox"
                            class="mt-2 text-[12px] text-[#888]"
                        >
                            Reconnect Outlook to use a shared inbox.
                        </p>

                        <!-- Editor -->
                        <div v-else-if="editingMailboxFor === detailsIntegration.id" class="mt-2 space-y-2">
                            <input
                                v-model="mailboxForm.mailbox"
                                type="email"
                                placeholder="shared-inbox@yourcompany.com"
                                class="w-full px-3 py-2 text-[13px]  bg-white focus:outline-none"
                                style="border:1px solid #e6e6e6;"
                                @keyup.enter="submitMailbox(detailsIntegration)"
                            />
                            <p class="text-[11px] text-[#888]">
                                You must already have access to this shared mailbox in Outlook. We'll verify before saving.
                            </p>
                            <p v-if="mailboxForm.errors.mailbox" class="text-[12px] text-red-500">{{ mailboxForm.errors.mailbox }}</p>
                            <div class="flex items-center gap-2">
                                <button
                                    @click="submitMailbox(detailsIntegration)"
                                    :disabled="mailboxForm.processing"
                                    class="dash-btn dash-btn--solid dash-btn--sm"
                                >
                                    <Loader2 v-if="mailboxForm.processing" class="h-3 w-3 animate-spin" />
                                    Use this inbox
                                </button>
                                <button
                                    @click="editingMailboxFor = null"
                                    class="text-[11px] text-[#888] hover:text-[#111] uppercase tracking-[0.12em]"
                                >Cancel</button>
                            </div>
                        </div>

                        <!-- Idle controls -->
                        <div v-else class="mt-2 flex items-center gap-3">
                            <button
                                @click="startEditMailbox(detailsIntegration)"
                                class="dash-btn dash-btn--solid dash-btn--sm"
                            >
                                <ChevronDown class="h-3.5 w-3.5" /> {{ detailsIntegration.selected_mailbox ? 'Change inbox' : 'Use a shared inbox' }}
                            </button>
                            <button
                                v-if="detailsIntegration.selected_mailbox"
                                @click="submitMailbox(detailsIntegration, '')"
                                :disabled="mailboxForm.processing"
                                class="text-[11px] text-[#888] hover:text-[#111] transition-colors uppercase tracking-[0.12em]"
                            >Use my own inbox</button>
                        </div>
                    </div>

                    <!-- Per-action toggles -->
                    <div v-if="(detailsIntegration.available_actions || []).length">
                        <div class="flex items-baseline justify-between mb-2">
                            <p class="dash-label !mb-0">Actions</p>
                            <p class="text-[11px] text-[#888]">
                                {{ enabledActionCount(detailsIntegration) }} of {{ detailsIntegration.available_actions.length }} enabled
                            </p>
                        </div>

                        <!-- Read-only mode: disables every write action at once. Hidden when the tool has no writes. -->
                        <div
                            v-if="hasWriteActions(detailsIntegration)"
                            class="flex items-center justify-between gap-3 px-3 py-2.5 mb-2 bg-[#f5f5f5]"
                            style="border:1px solid #e6e6e6;"
                        >
                            <div class="min-w-0">
                                <p class="text-[14px] font-semibold text-[#111]">Read-only mode</p>
                            </div>
                            <Switch
                                :checked="isReadOnly(detailsIntegration)"
                                @update:checked="toggleReadOnly(detailsIntegration)"
                                :aria-label="`${isReadOnly(detailsIntegration) ? 'Disable' : 'Enable'} read-only mode`"
                            />
                        </div>

                        <ul style="border:1px solid #e6e6e6;" class="overflow-hidden">
                            <li
                                v-for="action in detailsIntegration.available_actions"
                                :key="action"
                                class="flex items-center justify-between gap-3 px-3 py-2.5 [&:not(:last-child)]:border-b [&:not(:last-child)]:border-[#e6e6e6]"
                            >
                                <div class="flex items-center gap-2 min-w-0">
                                    <span class=" text-[12px] text-[#111] truncate">{{ action }}</span>
                                    <span
                                        :class="[
                                            'text-[9px] font-semibold uppercase tracking-wider px-1.5 py-0.5 shrink-0 rounded-md',
                                            permissionFor(detailsIntegration, action) === 'write'
                                                ? 'bg-[#ec4899] text-white'
                                                : 'bg-white text-[#888]'
                                        ]"
                                        style="border:1px solid #e6e6e6;"
                                    >{{ permissionFor(detailsIntegration, action) }}</span>
                                </div>
                                <Switch
                                    :checked="isActionEnabled(detailsIntegration, action)"
                                    @update:checked="toggleAction(detailsIntegration, action, isActionEnabled(detailsIntegration, action))"
                                    :aria-label="`${isActionEnabled(detailsIntegration, action) ? 'Disable' : 'Enable'} ${action}`"
                                />
                            </li>
                        </ul>
                    </div>

                    <!-- Footer: refresh the connection or disconnect it. -->
                    <div class="pt-4 flex items-center gap-2" style="border-top:1px solid #e6e6e6;">
                        <button type="button" @click="refresh(detailsIntegration)" class="dash-btn dash-btn--ghost dash-btn--sm">
                            <RefreshCw class="h-3.5 w-3.5" /> Refresh
                        </button>
                        <button type="button" @click="disconnect(detailsIntegration)" class="dash-btn dash-btn--danger dash-btn--sm ml-auto">
                            <Trash2 class="h-4 w-4" /> Disconnect
                        </button>
                    </div>
                </div>
            </div>
        </Modal>

        <!-- "What can this do?" help modal (not-connected providers) -->
        <Modal :show="!!helpProvider" max-width="lg" @close="closeHelp">
            <div v-if="helpProvider" class="p-6 bg-white rounded-[14px]" style="border:1px solid #e5e7eb; box-shadow:0 20px 50px rgba(0,0,0,0.25);">
                <!-- Header -->
                <div class="flex items-start gap-4 mb-5">
                    <div
                        :class="[
                            lookupTool(helpProvider.value)?.iconBg || 'bg-[#f5f5f5]',
                            'h-10 w-10 flex items-center justify-center shrink-0 overflow-hidden'
                        ]"
                        style="border:1px solid #e6e6e6;"
                    >
                        <img
                            v-if="lookupTool(helpProvider.value)?.imageUrl"
                            :src="lookupTool(helpProvider.value).imageUrl"
                            :alt="helpProvider.label"
                            class="h-5 w-5 object-contain"
                        />
                        <svg
                            v-else-if="lookupTool(helpProvider.value)?.svgPath"
                            viewBox="0 0 24 24"
                            class="h-5 w-5"
                            :fill="lookupTool(helpProvider.value).svgColor"
                            xmlns="http://www.w3.org/2000/svg"
                            aria-hidden="true"
                        >
                            <path :d="lookupTool(helpProvider.value).svgPath" />
                        </svg>
                        <span
                            v-else-if="lookupTool(helpProvider.value)"
                            class="text-[14px] font-bold"
                            :style="{ color: lookupTool(helpProvider.value).svgColor }"
                        >{{ lookupTool(helpProvider.value).initial }}</span>
                        <Plug v-else class="h-4 w-4 text-[#666]" />
                    </div>
                    <div class="flex-1 min-w-0">
                        <h3 class="dash-h2">{{ helpProvider.label }}</h3>
                        <p class="dash-sub mt-1">{{ helpProvider.description }}</p>
                    </div>
                    <button
                        @click="closeHelp"
                        aria-label="Close"
                        class="shrink-0 h-8 w-8 inline-flex items-center justify-center text-[#111] hover:bg-black hover:text-white transition-colors duration-150"
                        style="border:1px solid #e6e6e6;"
                    >
                        <X class="h-4 w-4" />
                    </button>
                </div>

                <!-- Trust badge: read-only vs read & write -->
                <div
                    v-if="helpProvider.read_only"
                    class="flex items-start gap-3 px-3 py-2.5 mb-5 bg-[#f0fdf4]"
                    style="border:1px solid #e6e6e6;"
                >
                    <Eye class="h-4 w-4 mt-0.5 shrink-0 text-[#16a34a]" />
                    <div class="min-w-0">
                        <p class="text-[13px] font-bold text-[#111]">Read-only</p>
                        <p class="text-[12px] text-[#555] mt-0.5">{{ employee.name }} can view this data but can never change anything in your account.</p>
                    </div>
                </div>
                <div
                    v-else
                    class="flex items-start gap-3 px-3 py-2.5 mb-5 bg-[#fff7ed]"
                    style="border:1px solid #e6e6e6;"
                >
                    <Pencil class="h-4 w-4 mt-0.5 shrink-0 text-[#b45309]" />
                    <div class="min-w-0">
                        <p class="text-[13px] font-bold text-[#111]">Read &amp; write</p>
                        <p class="text-[12px] text-[#555] mt-0.5">{{ employee.name }} mostly reads your data, and can make changes when you ask. You can switch on Read-only mode anytime after connecting.</p>
                    </div>
                </div>

                <!-- Capabilities -->
                <p class="dash-label">What {{ employee.name }} can do</p>
                <ul class="space-y-2">
                    <li
                        v-for="(capability, i) in helpProvider.capabilities"
                        :key="i"
                        class="flex items-start gap-2 text-[13px] text-[#111]"
                    >
                        <Check class="h-3.5 w-3.5 mt-0.5 shrink-0 text-[#16a34a]" />
                        <span>{{ capability }}</span>
                    </li>
                </ul>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>

<style scoped>
/* Connector cards + section headers (ENG-564) - clean rows on a light page. */
.conn-card {
    display: flex; align-items: center; gap: 12px;
    background: #fff; border: 1px solid #ececec; border-radius: 12px;
    padding: 14px 16px; box-shadow: 0 1px 2px rgba(0, 0, 0, 0.04);
    text-decoration: none; color: #111; transition: border-color .15s, box-shadow .15s;
}
.conn-card:hover { border-color: #dcdcdc; box-shadow: 0 4px 14px rgba(0, 0, 0, 0.06); }
.conn-card--stack { flex-direction: column; align-items: stretch; }
.conn-card--stack > .flex { width: 100%; }
.conn-card--soon { background: #f6f6f7; box-shadow: none; }
.conn-card--soon:hover { border-color: #ececec; box-shadow: none; }

.conn-ico { display: flex; align-items: center; justify-content: center; height: 36px; width: 36px; flex-shrink: 0; }
.conn-ico--soon { border-radius: 9px; background: #ececec; color: #9ca3af; font-weight: 700; font-size: 15px; }

.conn-connect {
    display: inline-flex; align-items: center; gap: 6px; white-space: nowrap;
    border: 1px solid #e0e0e0; border-radius: 9px; padding: 8px 14px;
    font-size: 13px; font-weight: 600; color: #111; background: #fff; transition: background .15s;
}
.conn-connect:hover { background: #f7f7f7; }
.conn-connect:disabled { opacity: .6; cursor: default; }

.conn-soon-pill {
    font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .06em;
    color: #9ca3af; border: 1px solid #e2e2e2; border-radius: 999px; padding: 4px 10px;
}

.conn-help {
    display: inline-flex; align-items: center; justify-content: center;
    height: 28px; width: 28px; border-radius: 999px; border: 0;
    background: transparent; color: #b6b8bd; cursor: pointer;
    transition: color .15s ease, background .15s ease, transform .15s ease;
}
.conn-help:hover { background: #eef2ff; color: #4f46e5; }
.conn-help:active { transform: scale(.92); }

.conn-head {
    display: flex; align-items: center; gap: 6px; cursor: pointer;
    background: none; border: 0; padding: 0; margin-bottom: 14px;
    font-size: 20px; font-weight: 700; letter-spacing: -0.01em; color: #111;
}
.conn-chev { height: 18px; width: 18px; color: #9ca3af; transition: transform .18s ease; }
.conn-chev--closed { transform: rotate(-90deg); }
</style>
