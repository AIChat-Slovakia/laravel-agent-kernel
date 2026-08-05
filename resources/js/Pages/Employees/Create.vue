<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref, computed, onMounted } from 'vue';
import { ArrowLeft, Bot, Code, Search, BarChart3 } from 'lucide-vue-next';

const props = defineProps({
    blueprints: Array,
    availableProviders: Array,
    availableModels: { type: Array, default: () => [] },
    billingOverview: { type: Object, default: () => ({}) },
});

// TEMPORARY: Skip blueprint selection - always use custom. Re-enable step 1 when blueprints are ready.
const step = ref(2);

onMounted(() => {
    trackEvent('employee_create_started');
});
const totalSteps = 4;
const stepTitles = ['Choose a Blueprint', 'Configure Basics', 'Connect Channels', 'Review & Create'];

// Models from backend config - source of truth is config/billing.php
const models = computed(() =>
    props.availableModels.map(m => ({
        value: m.id,
        label: m.label,
        tagline: m.tagline,
        desc: m.description,
        provider: m.provider,
        recommended: m.default ?? false,
        builtin: m.badge === 'Built-in',
        badge: m.badge,
    }))
);
const currentStepTitle = computed(() => stepTitles[step.value - 1] ?? '');

// The platform runs on one pinned model (ENG-890), so there is normally nothing
// to choose and the picker is hidden. Admins are still served the full list, and
// for them it reappears — that is the escape hatch for moving an agent off the
// pinned model.
const showModelPicker = computed(() => models.value.length > 1);

const form = useForm({
    name: '',
    blueprint_id: null,
    // No hardcoded fallback: the old one named a model id that no longer exists
    // in billing.models at all, so it could only ever have produced a validation
    // error. `model` is nullable and the controller fills in the configured
    // default, which is the single place that decision belongs.
    model: props.availableModels?.[0]?.id ?? null,
    config: {},
});

function selectBlueprint(id) {
    form.blueprint_id = form.blueprint_id === id ? null : id;
}

const hasName = computed(() => form.name.trim().length > 0);
const selectedBlueprintName = computed(
    () => props.blueprints?.find(b => b.id === form.blueprint_id)?.name || 'Custom'
);
const selectedModelLabel = computed(
    () => models.value.find(m => m.value === form.model)?.label || '-'
);

const canProceed = computed(() => {
    if (step.value === 2 && !hasName.value) return false;
    return true;
});

function nextStep() {
    if (step.value < totalSteps && canProceed.value) step.value++;
}

function prevStep() {
    // TEMPORARY: don't go back to step 1 (blueprint selection is skipped)
    if (step.value > 2) step.value--;
}

function submit() {
    form.post(route('employees.store'), {
        onSuccess: () => {
            trackEvent('employee_create_completed', { model: form.model });
        },
    });
}
</script>

<template>
    <Head title="Add to Team" />

    <AuthenticatedLayout>
        <div class="p-6 sm:p-8">
        <Link :href="route('employees.index')" class="inline-flex items-center gap-1.5 mb-6 dash-label hover:text-[#000] transition-colors duration-150">
            <ArrowLeft class="h-3.5 w-3.5" />
            Employees
        </Link>

        <div>
            <!-- Step Indicator -->
            <div class="mb-6 sm:mb-8">
                <div class="mb-3 flex items-center justify-between gap-3">
                    <p class="dash-label">
                        Step {{ step }} of {{ totalSteps }} <!-- TEMPORARY: step 1 is auto-completed (custom blueprint) -->
                    </p>
                    <p class="dash-h2">{{ currentStepTitle }}</p>
                </div>
                <div class="flex items-center gap-2">
                    <template v-for="s in totalSteps" :key="s">
                        <div
                            :class="[
                                'h-9 w-9 flex items-center justify-center text-[13px] dash-display border border-black transition-colors duration-200',
                                s === step ? 'bg-[#ec4899] text-white' : s < step ? 'bg-black text-white' : 'bg-white text-[#888]' /* TEMPORARY: step 1 always shows completed since blueprint is skipped */
                            ]"
                        >{{ s }}</div>
                    </template>
                </div>
            </div>

            <div class="dash-card p-4 sm:p-8">
                <!-- Step 1: Choose Blueprint -->
                <div v-show="step === 1">
                    <h3 class="dash-h2 mb-1">Choose a Blueprint</h3>
                    <p class="dash-sub mb-5 sm:mb-6">Start with a template or build from scratch.</p>

                    <div v-if="blueprints?.length" class="mb-5 grid grid-cols-1 gap-3 sm:mb-6 sm:grid-cols-2 sm:gap-4">
                        <button
                            v-for="bp in blueprints"
                            :key="bp.id"
                            type="button"
                            @click="selectBlueprint(bp.id)"
                            :class="[
                                'dash-card p-4 text-left transition-all duration-200 sm:p-5',
                                form.blueprint_id === bp.id
                                    ? 'dash-card--accent'
                                    : 'hover:-translate-y-0.5'
                            ]"
                        >
                            <div class="mb-2">
                                <Code v-if="bp.name?.includes('Engineer') || bp.name?.includes('Developer')" class="h-5 w-5 text-black sm:h-6 sm:w-6" />
                                <Search v-else-if="bp.name?.includes('SEO')" class="h-5 w-5 text-black sm:h-6 sm:w-6" />
                                <BarChart3 v-else-if="bp.name?.includes('Data') || bp.name?.includes('Analyst')" class="h-5 w-5 text-black sm:h-6 sm:w-6" />
                                <Bot v-else class="h-5 w-5 text-black sm:h-6 sm:w-6" />
                            </div>
                            <h4 class="font-bold text-[15px]">{{ bp.name }}</h4>
                            <p class="dash-sub mt-1">{{ bp.description }}</p>
                        </button>

                    </div>

                    <div v-else class="mb-6 p-4" style="border:1px dashed #999;background:#f6f6f6;">
                        <p class="dash-sub">
                            No blueprint templates are available yet. Click <span class="font-bold text-black">Next</span> to continue with a custom setup.
                        </p>
                    </div>
                </div>

                <!-- Step 2: Configure Basics -->
                <div v-show="step === 2">
                    <h3 class="dash-h2 mb-1">Configure Basics</h3>
                    <p class="dash-sub mb-5 sm:mb-6">Give your new hire a name and choose their brain.</p>

                    <div class="space-y-5 sm:space-y-6">
                        <div>
                            <label for="name" class="dash-label">Employee Name</label>
                            <input
                                id="name"
                                v-model="form.name"
                                type="text"
                                class="dash-input"
                                placeholder="e.g., Jake, Sarah, Marketing Bot"
                                inputmode="text"
                                autocapitalize="words"
                                enterkeyhint="next"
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
                            <label class="dash-label">AI Model</label>
                            <div class="space-y-3">
                                <label
                                    v-for="m in models"
                                    :key="m.value"
                                    :class="[
                                        'flex cursor-pointer items-start gap-3 dash-card p-3.5 transition-all duration-200 sm:p-4',
                                        form.model === m.value
                                            ? 'dash-card--accent'
                                            : 'hover:-translate-y-0.5'
                                    ]"
                                >
                                    <input
                                        type="radio"
                                        :value="m.value"
                                        v-model="form.model"
                                        class="mt-1 h-4 w-4 accent-[#ec4899]"
                                    />
                                    <div>
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="font-bold text-black">{{ m.label }}</span>
                                            <span v-if="m.builtin" class="dash-pill">Built-in (included)</span>
                                            <span v-else-if="m.recommended" class="dash-pill">Recommended</span>
                                        </div>
                                        <p v-if="m.tagline" class="text-sm font-medium text-[#333] mt-0.5">{{ m.tagline }}</p>
                                        <p class="dash-sub">{{ m.desc }}</p>
                                    </div>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Step 3: Connect Channels -->
                <div v-show="step === 3">
                    <h3 class="dash-h2 mb-1">Connect Channels (Optional)</h3>
                    <p class="dash-sub mb-5 sm:mb-6">Connect channels so your employee can chat with your team.</p>

                    <div class="space-y-6 sm:space-y-8">
                        <!-- Slack Section -->
                        <div>
                            <h4 class="dash-label flex items-center gap-2">
                                <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none"><path d="M5.042 15.165a2.528 2.528 0 0 1-2.52 2.523A2.528 2.528 0 0 1 0 15.165a2.527 2.527 0 0 1 2.522-2.52h2.52v2.52zm1.271 0a2.527 2.527 0 0 1 2.521-2.52 2.527 2.527 0 0 1 2.521 2.52v6.313A2.528 2.528 0 0 1 8.834 24a2.528 2.528 0 0 1-2.521-2.522v-6.313zM8.834 5.042a2.528 2.528 0 0 1-2.521-2.52A2.528 2.528 0 0 1 8.834 0a2.528 2.528 0 0 1 2.521 2.522v2.52H8.834zm0 1.271a2.528 2.528 0 0 1 2.521 2.521 2.528 2.528 0 0 1-2.521 2.521H2.522A2.528 2.528 0 0 1 0 8.834a2.528 2.528 0 0 1 2.522-2.521h6.312zM18.956 8.834a2.528 2.528 0 0 1 2.522-2.521A2.528 2.528 0 0 1 24 8.834a2.528 2.528 0 0 1-2.522 2.521h-2.522V8.834zm-1.27 0a2.528 2.528 0 0 1-2.523 2.521 2.527 2.527 0 0 1-2.52-2.521V2.522A2.527 2.527 0 0 1 15.163 0a2.528 2.528 0 0 1 2.523 2.522v6.312zM15.163 18.956a2.528 2.528 0 0 1 2.523 2.522A2.528 2.528 0 0 1 15.163 24a2.527 2.527 0 0 1-2.52-2.522v-2.522h2.52zm0-1.27a2.527 2.527 0 0 1-2.52-2.523 2.527 2.527 0 0 1 2.52-2.52h6.315A2.528 2.528 0 0 1 24 15.163a2.528 2.528 0 0 1-2.522 2.523h-6.315z" fill="currentColor"/></svg>
                                Slack
                            </h4>
                            <div class="dash-card--flat p-4 sm:p-5">
                                <p class="dash-sub">You can connect Slack with one click after creating your employee - no setup needed.</p>
                            </div>
                        </div>

                    </div>
                </div>

                <!-- Step 4: Review & Pay -->
                <div v-show="step === 4">
                    <h3 class="dash-h2 mb-1">Review & Create</h3>
                    <p class="dash-sub mb-5 sm:mb-6">Review the details for your new hire.</p>

                    <div class="space-y-4 dash-card--flat p-4 sm:p-6" style="background:#f6f6f6;">
                        <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                            <span class="dash-label">Name</span>
                            <span class="text-sm text-black sm:text-right">{{ form.name || '-' }}</span>
                        </div>
                        <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                            <span class="dash-label">Blueprint</span>
                            <span class="text-sm text-black sm:text-right">{{ selectedBlueprintName }}</span>
                        </div>
                        <!-- Only worth reviewing when it was a choice. -->
                        <div v-if="showModelPicker" class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                            <span class="dash-label">Model</span>
                            <span class="text-sm text-black sm:text-right">{{ selectedModelLabel }}</span>
                        </div>
                        <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                            <span class="dash-label">Slack</span>
                            <span class="text-sm text-black sm:text-right">Connect after creation</span>
                        </div>
                    </div>

                    <div class="mt-6 dash-card--flat p-4" style="background:#f6f6f6;">
                        <p class="text-sm text-black">
                            ✅ Provisioning starts immediately after creation.
                        </p>
                    </div>
                </div>

                <!-- Navigation -->
                <div class="mobile-action-bar sticky bottom-0 z-10 -mx-4 mt-7 border-t border-black bg-white/95 px-4 pt-3 backdrop-blur sm:static sm:z-auto sm:mx-0 sm:mt-8 sm:border-0 sm:bg-transparent sm:px-0 sm:pt-0">
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                        <button
                            v-if="step > 2"
                            type="button"
                            @click="prevStep"
                            class="dash-btn dash-btn--ghost w-full sm:w-auto"
                        >
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7" />
                            </svg>
                            Back
                        </button>
                        <div v-else class="hidden sm:block"></div>

                        <button
                            v-if="step < totalSteps"
                            type="button"
                            @click="nextStep"
                            :disabled="!canProceed"
                            class="dash-btn dash-btn--accent w-full sm:w-auto"
                        >
                            Next
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                            </svg>
                        </button>

                        <button
                            v-if="step === totalSteps"
                            @click="submit"
                            :disabled="form.processing"
                            class="dash-btn dash-btn--accent w-full sm:w-auto"
                        >
                            <svg v-if="form.processing" class="animate-spin h-4 w-4" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                            </svg>
                            Create Employee
                        </button>
                    </div>
                </div>
            </div>
        </div>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.mobile-action-bar {
    padding-bottom: calc(0.75rem + env(safe-area-inset-bottom, 0px));
}

@media (min-width: 640px) {
    .mobile-action-bar {
        padding-bottom: 0;
    }
}
</style>
