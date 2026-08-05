<script setup>
/**
 * Shared Settings sub-navigation (Account · Billing & usage · Connectors ·
 * Automations · Model · Admin). The Admin tab only appears for admins.
 * Rendered at the top of every Settings-hub page so those routes read as one
 * tabbed hub rather than separate destinations. The active tab is passed in.
 * Connectors, Automations and Model are per-agent, so their links target the
 * given employee (or the first sidebar agent as a fallback). Billing & usage
 * is the merged Billing page (the old standalone Usage page redirects there).
 */
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { User, CreditCard, Cpu, Shield, Plug, CalendarClock } from 'lucide-vue-next';

const props = defineProps({
    // Which tab is active: 'account' | 'billing' | 'connectors' | 'automations' | 'model'.
    active: { type: String, required: true },
    // Employee id for the per-agent links (defaults to the first sidebar agent).
    usageEmployeeId: { type: [String, Number], default: null },
});

const page = usePage();
const agentId = computed(
    () => props.usageEmployeeId ?? page.props.sidebar_employees?.[0]?.id ?? null,
);

const tabs = computed(() => [
    { key: 'account', label: 'Account', icon: User, href: route('settings.index') },
    { key: 'billing', label: 'Billing & usage', icon: CreditCard, href: route('billing.index') },
    {
        key: 'connectors', label: 'Connectors', icon: Plug,
        href: agentId.value ? route('employees.integrations.index', agentId.value) : null,
    },
    {
        key: 'automations', label: 'Automations', icon: CalendarClock,
        href: agentId.value ? route('employees.jobs', agentId.value) : null,
    },
    {
        key: 'model', label: 'Model', icon: Cpu,
        href: agentId.value ? route('employees.model-config.edit', agentId.value) : null,
    },
    // Admin lives in the hub too, but only for admins.
    ...(page.props.auth?.user?.is_admin
        ? [{ key: 'admin', label: 'Admin', icon: Shield, href: route('admin.dashboard') }]
        : []),
]);
</script>

<template>
    <div data-testid="settings-tabs" class="flex flex-wrap gap-1 border-b mb-6" style="border-color:#e5e7eb;">
        <component
            :is="tab.href ? Link : 'span'"
            v-for="tab in tabs" :key="tab.key" :href="tab.href || undefined"
            class="inline-flex items-center gap-2 px-4 py-2.5 text-[13px] font-semibold transition-colors -mb-px border-b-2"
            :class="{ 'opacity-40 cursor-default': !tab.href }"
            :style="active === tab.key
                ? { color: '#ec4899', borderColor: '#ec4899' }
                : { color: '#6b7280', borderColor: 'transparent' }"
        >
            <component :is="tab.icon" class="h-4 w-4" />
            {{ tab.label }}
        </component>
    </div>
</template>
