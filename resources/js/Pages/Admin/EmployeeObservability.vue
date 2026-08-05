<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { ArrowLeft, ExternalLink } from 'lucide-vue-next';

const props = defineProps({
    employee: Object,
    debug_enabled: { type: Boolean, default: false },
    horizon_url: { type: String, default: '' },
});

// Platform-native observability only. The VM inspection surfaces (ClawMetry,
// Opik, VM Health, Agent-VM logs) were removed with the VM runtime (ENG-715);
// per-turn LLM + tool-call detail is served by the admin API endpoints, and
// Horizon is an external queue dashboard that can't be iframed, so it opens in
// a new browser tab.
const externalLinks = computed(() =>
    props.horizon_url ? [{ id: 'horizon', label: 'Queues (Horizon)', href: props.horizon_url }] : [],
);
</script>

<template>
    <Head :title="`Observability - ${employee.name}`" />

    <AuthenticatedLayout>
        <div class="p-6 sm:p-8">
            <!-- Top nav / header -->
            <header class="flex items-end justify-between gap-4 flex-wrap pb-5" style="border-bottom:1px solid #000;">
                <div>
                    <Link :href="route('admin.dashboard')" class="dash-eyebrow inline-flex items-center gap-1.5 hover:text-[#000] transition-colors">
                        <ArrowLeft class="h-3.5 w-3.5" />Admin Dashboard
                    </Link>
                    <h1 class="dash-h1 mt-2">{{ employee.name }}</h1>
                    <h2 class="dash-h2 mt-1">Observability</h2>
                </div>
                <span class="dash-pill shrink-0">{{ employee.status.label }}</span>
            </header>

            <div v-if="externalLinks.length" class="flex gap-2 mt-6 mb-6">
                <a
                    v-for="link in externalLinks"
                    :key="link.id"
                    :href="link.href"
                    target="_blank"
                    rel="noopener"
                    class="inline-flex items-center gap-1.5 px-4 py-2 text-[12px] font-semibold uppercase tracking-[0.12em] font-['JetBrains_Mono'] transition-colors"
                    style="background:#fff;color:#000;border:1px solid #000;"
                >
                    {{ link.label }}
                    <ExternalLink class="h-3 w-3" />
                </a>
            </div>

            <div class="dash-card--flat p-12 text-center mt-6">
                <h2 class="dash-h2">Turn &amp; tool-call detail</h2>
                <p class="dash-sub mt-2">
                    Per-turn LLM calls, tool runs, sessions, errors and integration state for this
                    employee are served by the platform observability API endpoints. Queue health
                    lives in the Horizon dashboard above.
                </p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
