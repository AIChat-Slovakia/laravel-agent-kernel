<script setup>
import { usePage } from '@inertiajs/vue3';
import { ref, watch, computed } from 'vue';

const page = usePage();
const show = ref(false);
const message = ref('');
const type = ref('success');

const flash = computed(() => page.props.flash);

watch(flash, (val) => {
    if (val?.success) {
        message.value = val.success;
        type.value = 'success';
        show.value = true;
    } else if (val?.error) {
        message.value = val.error;
        type.value = 'error';
        show.value = true;
    }
    if (show.value) {
        setTimeout(() => { show.value = false; }, 4000);
    }
}, { immediate: true, deep: true });
</script>

<template>
    <Transition
        enter-active-class="transition ease-out duration-300"
        enter-from-class="opacity-0 translate-y-2"
        enter-to-class="opacity-100 translate-y-0"
        leave-active-class="transition ease-in duration-200"
        leave-from-class="opacity-100 translate-y-0"
        leave-to-class="opacity-0 translate-y-2"
    >
        <div v-if="show" class="fixed top-4 right-4 z-50 max-w-md">
            <div
                :class="[
                    'rounded-lg px-4 py-3 shadow-lg flex items-center gap-3',
                    type === 'success' ? 'bg-green-50 border border-green-200 text-green-800' : 'bg-red-50 border border-red-200 text-red-800'
                ]"
            >
                <span v-if="type === 'success'" class="text-green-500">✓</span>
                <span v-else class="text-red-500">✕</span>
                <span class="text-sm font-medium">{{ message }}</span>
                <button @click="show = false" class="ml-auto text-gray-400 hover:text-gray-600">&times;</button>
            </div>
        </div>
    </Transition>
</template>
