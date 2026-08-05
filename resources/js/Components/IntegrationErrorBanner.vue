<script setup>
import { usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    // Transient errors sourced from callback query params (e.g. ?meta=error&message=...).
    // Shape: [{ id, label, error_message }]. No DB row exists for these, so no reconnect URL.
    transientErrors: {
        type: Array,
        default: () => [],
    },
});

const page = usePage();

const dbErrors = computed(() => {
    const raw = page.props.integration_errors;
    return Array.isArray(raw) ? raw : [];
});

const allErrors = computed(() => [
    ...props.transientErrors.map((err) => ({ ...err, status: 'transient' })),
    ...dbErrors.value,
]);

// Local dismiss state. Keyed by a stable hash of the error contents so a new
// error on the same integration re-surfaces the banner.
const dismissedKeys = ref(loadDismissed());

function loadDismissed() {
    try {
        const stored = sessionStorage.getItem('integration_error_dismissed');
        return stored ? new Set(JSON.parse(stored)) : new Set();
    } catch {
        return new Set();
    }
}

function persistDismissed() {
    try {
        sessionStorage.setItem(
            'integration_error_dismissed',
            JSON.stringify(Array.from(dismissedKeys.value)),
        );
    } catch {
        // ignore
    }
}

function keyFor(err) {
    return `${err.id}::${err.status}::${err.error_message ?? ''}`;
}

const visible = computed(() =>
    allErrors.value.filter((err) => !dismissedKeys.value.has(keyFor(err))),
);

function dismiss(err) {
    dismissedKeys.value.add(keyFor(err));
    dismissedKeys.value = new Set(dismissedKeys.value);
    persistDismissed();
}

function title(err) {
    return `Failed to connect ${err.label}`;
}
</script>

<template>
    <div v-if="visible.length" class="space-y-2">
        <div
            v-for="err in visible"
            :key="err.id"
            class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-red-800 flex items-start gap-3"
            role="alert"
        >
            <span class="text-red-500 mt-0.5">✕</span>
            <div class="flex-1 text-sm">
                <p class="font-semibold">{{ title(err) }}</p>
                <p v-if="err.error_message" class="mt-1 text-red-700">{{ err.error_message }}</p>
            </div>
            <button
                type="button"
                @click="dismiss(err)"
                class="text-red-400 hover:text-red-600"
                aria-label="Dismiss"
            >&times;</button>
        </div>
    </div>
</template>
