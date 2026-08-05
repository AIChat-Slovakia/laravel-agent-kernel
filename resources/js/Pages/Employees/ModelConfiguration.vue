<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import SettingsTabs from '@/Components/SettingsTabs.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Loader2, ChevronLeft, Check } from 'lucide-vue-next';
import { ToggleGroup, ToggleGroupItem } from '@/Components/ui/toggle-group';
import { Switch } from '@/Components/ui/switch';

const props = defineProps({
    employee: { type: Object, required: true },
    availableModels: { type: Array, default: () => [] },
    thinkingLevels: { type: Array, default: () => ['none', 'low', 'medium', 'high'] },
    visibilityModes: { type: Array, default: () => ['off', 'streamed'] },
    currentConfig: {
        type: Object,
        default: () => ({ model: '', model_thinking: {}, reasoning_visibility: 'streamed', final_message_only: false }),
    },
});

// Model ids in `config('billing.models')` are already prefixed with `litellm/`
// (e.g. "litellm/qwen3.6-plus"), so we use `m.id` directly throughout -
// re-prefixing would produce "litellm/litellm/…" and never match.
const currentModelId = props.currentConfig.model || props.employee.model;

// Seed a thinking level for every offered model AND for whatever this employee
// is actually on. The second half matters since ENG-890 narrowed the offered
// list: an employee left on a legacy id is no longer in `availableModels`, and
// without this its thinking control would bind to undefined.
const initialModelThinking = [...props.availableModels.map(m => m.id), currentModelId]
    .filter(Boolean)
    .reduce((acc, id) => {
        acc[id] = props.currentConfig.model_thinking?.[id] ?? 'medium';
        return acc;
    }, {});

const form = useForm({
    model: currentModelId,
    model_thinking: initialModelThinking,
    reasoning_visibility: props.currentConfig.reasoning_visibility || 'streamed',
    // Backend field stays `final_message_only`; the UI presents its inverse as
    // "Show interim messages". Default = show them (final_message_only false).
    final_message_only: props.currentConfig.final_message_only ?? false,
});

const thinkingLabel = (level) => ({
    none: 'None', low: 'Low', medium: 'Medium', high: 'High',
}[level] ?? level);

function setPrimary(modelId) {
    form.model = modelId;
}

function setThinking(modelId, level) {
    form.model_thinking[modelId] = level;
}

// ENG-890: the platform runs on one pinned model, so there is normally no
// primary to pick and the card grid would collapse to a single card — which
// reads as a bug rather than a decision. With one model this page presents the
// thinking level as what it actually is: a setting. The grid returns for an
// admin, who is served the full list.
const showModelPicker = computed(() => props.availableModels.length > 1);

const activeModelLabel = computed(
    () => props.availableModels.find(m => m.id === form.model)?.label ?? form.model
);

function submit() {
    trackEvent('employee_model_config_saved', {
        model: form.model,
        visibility: form.reasoning_visibility,
        final_message_only: form.final_message_only,
    });
    form.put(route('employees.model-config.update', props.employee.id), {
        preserveScroll: true,
    });
}

const isOnline = props.employee.status === 'online';
</script>

<template>
    <Head :title="`Model configuration · ${employee.name}`" />

    <AuthenticatedLayout>
        <div class="p-6 sm:p-8">
            <form @submit.prevent="submit">


                <!-- Header with save button on the right -->
                <header class="mb-6 flex items-end justify-between gap-4 flex-wrap pb-5" style="border-bottom:1px solid #e6e6e6;">
                    <div>
                        <h1 class="dash-h1">Model configuration</h1>
                        <p class="dash-sub mt-2">
                            {{ showModelPicker
                                ? 'Pick the primary model, tune how hard each model thinks, and decide whether reasoning is visible.'
                                : 'Tune how hard this agent thinks, and decide whether its reasoning is visible in chat.' }}
                        </p>
                    </div>
                    <button
                        type="submit"
                        :disabled="form.processing || !form.isDirty"
                        class="dash-btn dash-btn--solid shrink-0"
                    >
                        <Loader2 v-if="form.processing" class="h-3.5 w-3.5 animate-spin" />
                        {{ form.processing ? 'Saving…' : 'Save changes' }}
                    </button>
                </header>

                <SettingsTabs active="model" :usage-employee-id="employee.id" class="mb-6" />

                <!-- Offline banner -->
                <div v-if="!isOnline" class="dash-card--flat p-3 mb-6 text-[12px]" style="border-left:4px solid #ec4899;">
                    This agent isn't online right now - saved changes will apply on the next provisioning.
                </div>

                <!-- One model: the thinking level is a setting, not a list.
                     One control, one line of microcopy. -->
                <section v-if="!showModelPicker" class="dash-card p-5 mb-6">
                    <h2 class="dash-h2 mb-1">Thinking depth</h2>
                    <p class="dash-sub mb-4">
                        How hard {{ activeModelLabel }} thinks before it answers. Deeper is slower.
                    </p>
                    <ToggleGroup
                        type="single"
                        :model-value="form.model_thinking[form.model]"
                        @update:model-value="(v) => v && setThinking(form.model, v)"
                        class="w-full max-w-sm"
                        :aria-label="`${activeModelLabel} thinking level`"
                    >
                        <ToggleGroupItem
                            v-for="level in thinkingLevels"
                            :key="level"
                            :value="level"
                            class="flex-1 uppercase tracking-[0.08em]"
                        >{{ thinkingLabel(level) }}</ToggleGroupItem>
                    </ToggleGroup>
                    <p
                        v-if="form.errors[`model_thinking.${form.model}`]"
                        class="mt-2 text-[12px] text-red-600"
                    >{{ form.errors[`model_thinking.${form.model}`] }}</p>
                    <p v-if="form.errors.model" class="mt-2 text-[12px] text-red-600">{{ form.errors.model }}</p>
                </section>

                <!-- Models: combined primary picker + per-model thinking level -->
                <section v-else class="dash-card p-5 mb-6">
                    <h2 class="dash-h2 mb-1">Models</h2>
                    <p class="dash-sub mb-4">
                        Click a row to set it as the primary model. Adjust how deeply each model thinks with the segmented control.
                    </p>
                    <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        <div
                            v-for="m in availableModels"
                            :key="m.id"
                            class="p-3.5 rounded-xl transition-colors duration-150 flex flex-col gap-3"
                            :style="form.model === m.id
                                ? { border:'1px solid #111', background:'#fafafa', boxShadow:'0 0 0 1.5px #111, 0 2px 8px rgba(0,0,0,0.06)' }
                                : { border:'1px solid #e6e6e6', background:'#fff' }"
                        >
                            <button
                                type="button"
                                @click="setPrimary(m.id)"
                                class="flex items-start gap-2.5 text-left w-full"
                            >
                                <span
                                    class="h-4 w-4 shrink-0 rounded-full flex items-center justify-center mt-0.5"
                                    :style="form.model === m.id
                                        ? { border:'1px solid #e6e6e6', background:'#1f1f1f' }
                                        : { border:'1px solid #e6e6e6', background:'#fff' }"
                                >
                                    <Check v-if="form.model === m.id" class="h-2.5 w-2.5 text-white" />
                                </span>
                                <span class="min-w-0">
                                    <span class="block text-[13px] font-bold text-[#111] leading-snug">{{ m.label }}</span>
                                    <span v-if="m.tagline" class="block text-[11px] text-[#666] leading-snug">{{ m.tagline }}</span>
                                </span>
                            </button>

                            <ToggleGroup
                                type="single"
                                :model-value="form.model_thinking[m.id]"
                                @update:model-value="(v) => v && setThinking(m.id, v)"
                                class="w-full mt-auto"
                                :aria-label="`${m.label} thinking level`"
                            >
                                <ToggleGroupItem
                                    v-for="level in thinkingLevels"
                                    :key="level"
                                    :value="level"
                                    class="flex-1 uppercase tracking-[0.08em]"
                                >{{ thinkingLabel(level) }}</ToggleGroupItem>
                            </ToggleGroup>
                            <p
                                v-if="form.errors[`model_thinking.${m.id}`]"
                                class="text-[12px] text-red-600"
                            >{{ form.errors[`model_thinking.${m.id}`] }}</p>
                        </div>
                    </div>
                    <p v-if="form.errors.model" class="mt-2 text-[12px] text-red-600">{{ form.errors.model }}</p>
                </section>

                <!-- Chat display: the two visibility toggles, grouped compactly.
                     "Show thinking" = reasoning_visibility; "Show interim
                     messages" = inverse of final_message_only. -->
                <section class="dash-card p-5 mb-6">
                    <h2 class="dash-h2 mb-3">Chat display</h2>
                    <div class="flex flex-col gap-3">
                        <div class="mcfg-toggle-cell">
                            <span class="mcfg-toggle-label">Show thinking</span>
                            <Switch
                                :checked="form.reasoning_visibility === 'streamed'"
                                @update:checked="(v) => form.reasoning_visibility = v ? 'streamed' : 'off'"
                                aria-label="Show thinking"
                            />
                        </div>
                        <div class="mcfg-toggle-cell">
                            <span class="mcfg-toggle-label">Show interim messages</span>
                            <Switch
                                :checked="!form.final_message_only"
                                @update:checked="(v) => form.final_message_only = !v"
                                aria-label="Show interim messages"
                            />
                        </div>
                    </div>
                    <p v-if="form.errors.reasoning_visibility" class="mt-2 text-[12px] text-red-600">{{ form.errors.reasoning_visibility }}</p>
                    <p v-if="form.errors.final_message_only" class="mt-2 text-[12px] text-red-600">{{ form.errors.final_message_only }}</p>
                </section>
            </form>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
/* Toggle as a bordered cell: title left, switch right. Stacked, width-limited
   so they read as controls rather than full-width bars. */
.mcfg-toggle-cell {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    width: 100%;
    max-width: 24rem;
    padding: 12px 14px;
    border: 1px solid #e6e6e6;
    border-radius: 12px;
    background: #fff;
}
.mcfg-toggle-label {
    font-size: 13px;
    font-weight: 700;
    color: #111;
}
</style>
