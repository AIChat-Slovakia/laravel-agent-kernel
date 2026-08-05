<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft, ExternalLink, Loader2, Check } from 'lucide-vue-next';
import { computed, ref, onMounted, onUnmounted } from 'vue';

const props = defineProps({
    employee: Object,
    blueprints: Array,
    availableModels: { type: Array, default: () => [] },
});

// Models from backend config - source of truth is config/billing.php
const AVAILABLE_MODELS = computed(() =>
    props.availableModels.map(m => ({ value: m.id, label: m.badge ? `${m.label} (${m.badge})` : m.label }))
);

// An employee sitting on an id the platform no longer offers keeps it, and the
// select shows it as "(current)".
const isOnLegacyModel = computed(() =>
    !!props.employee.model && !AVAILABLE_MODELS.value.some(m => m.value === props.employee.model)
);

// The platform runs on one pinned model (ENG-890), so there is normally nothing
// to choose and the select is hidden. It reappears whenever a choice genuinely
// exists: for an admin (the full list) or for an employee on a legacy model,
// which needs a way back onto the pinned one.
const showModelPicker = computed(
    () => AVAILABLE_MODELS.value.length + (isOnLegacyModel.value ? 1 : 0) > 1
);

const form = useForm({
    name: props.employee.name,
    model: props.employee.model,
    config: props.employee.config || {},
});

const connectingSlack = ref(false);

function connectSlack() {
    connectingSlack.value = true;
    fetch(route('employees.integrations.redirect', {
        employee: props.employee.id,
        provider: 'slack',
    }), {
        headers: { 'Accept': 'application/json' },
    })
        .then(res => res.json())
        .then(data => { window.location.href = data.url; })
        .catch(() => { connectingSlack.value = false; });
}

function submit() {
    form.put(route('employees.update', props.employee.id));
}

// Clear the stale spinner when the page is restored from bfcache
// (user redirected to Slack OAuth, then pressed browser back).
function handlePageShow(e) {
    if (e.persisted) connectingSlack.value = false;
}
onMounted(() => window.addEventListener('pageshow', handlePageShow));
onUnmounted(() => window.removeEventListener('pageshow', handlePageShow));
</script>

<template>
    <Head :title="`Edit ${employee.name}`" />

    <AuthenticatedLayout>
        <div class="p-6 sm:p-8">

            <div>
                <header class="mb-6 pb-5" style="border-bottom:1px solid #000;">
                    <h1 class="dash-h1">Edit employee</h1>
                    <p class="dash-sub mt-2">
                        Update the name{{ showModelPicker ? ', model' : '' }} and integrations for {{ employee.name }}.
                    </p>
                </header>

                <div class="dash-card p-6">
                    <form @submit.prevent="submit" class="space-y-6">
                        <div>
                            <label for="name" class="dash-label">Employee Name</label>
                            <input
                                id="name"
                                v-model="form.name"
                                type="text"
                                class="dash-input"
                                required
                            />
                            <Transition
                                enter-active-class="transition ease-[cubic-bezier(0.16,1,0.3,1)] duration-200"
                                enter-from-class="opacity-0 -translate-y-1"
                                enter-to-class="opacity-100 translate-y-0"
                            >
                                <p v-if="form.errors.name" class="mt-2 text-sm text-red-500">{{ form.errors.name }}</p>
                            </Transition>
                        </div>

                        <div v-if="showModelPicker">
                            <label for="model" class="dash-label">AI Model</label>
                            <select id="model" v-model="form.model" class="dash-select">
                                <option v-for="m in AVAILABLE_MODELS" :key="m.value" :value="m.value">{{ m.label }}</option>
                                <!-- Show legacy model if not in list -->
                                <option
                                    v-if="isOnLegacyModel"
                                    :value="employee.model"
                                >{{ employee.model }} (current)</option>
                            </select>
                            <Transition
                                enter-active-class="transition ease-[cubic-bezier(0.16,1,0.3,1)] duration-200"
                                enter-from-class="opacity-0 -translate-y-1"
                                enter-to-class="opacity-100 translate-y-0"
                            >
                                <p v-if="form.errors.model" class="mt-2 text-sm text-red-500">{{ form.errors.model }}</p>
                            </Transition>
                        </div>

                        <!-- Slack -->
                        <div class="pt-5" style="border-top:1px solid #000;">
                            <h3 class="dash-label">Slack</h3>
                            <span v-if="employee.slack_connected" class="dash-pill">
                                <span class="dash-dot" style="background:#22c55e;" />
                                <Check class="h-3.5 w-3.5" />
                                Slack workspace connected
                            </span>
                            <button
                                v-else
                                type="button"
                                @click="connectSlack"
                                :disabled="connectingSlack"
                                class="dash-btn dash-btn--ghost dash-btn--sm"
                            >
                                <Loader2 v-if="connectingSlack" class="h-3.5 w-3.5 animate-spin" />
                                <ExternalLink v-else class="h-3.5 w-3.5" />
                                {{ connectingSlack ? 'Redirecting...' : 'Connect Slack' }}
                            </button>
                        </div>

                        <div class="flex items-center justify-end gap-3 pt-5" style="border-top:1px solid #000;">
                            <Link :href="route('employees.show', employee.id)" class="dash-btn dash-btn--ghost">
                                Cancel
                            </Link>
                            <button type="submit" :disabled="form.processing" class="dash-btn dash-btn--solid">
                                <svg v-if="form.processing" class="animate-spin h-4 w-4" fill="none" viewBox="0 0 24 24">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                </svg>
                                Save Changes
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
