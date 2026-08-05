<script setup>
import { onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';

const visible = ref(false);

onMounted(() => {
    setTimeout(() => visible.value = true, 50);
});
</script>

<template>
    <div class="min-h-screen bg-[#f6f6f7] flex items-center justify-center px-5 py-8">
        <div
            :class="[
                'w-full max-w-[440px] transition-all duration-[600ms] ease-[cubic-bezier(0.16,1,0.3,1)]',
                visible ? 'opacity-100 translate-y-0' : 'opacity-0 translate-y-4'
            ]"
        >
            <!-- Logo -->
            <div class="flex items-center justify-center gap-2.5 mb-8">
                <Link href="/" class="flex items-center gap-2.5 group">
                    <svg width="32" height="32" viewBox="0 0 32 32" fill="none" xmlns="http://www.w3.org/2000/svg" class="transition-transform duration-300 ease-[cubic-bezier(0.16,1,0.3,1)] group-hover:scale-105">
                        <rect width="32" height="32" rx="8" fill="#1a1a1a"/>
                        <path d="M8 12.5C8 10.567 9.567 9 11.5 9H15C17.761 9 20 11.239 20 14C20 16.761 17.761 19 15 19H12V23H8V12.5Z" fill="white"/>
                        <circle cx="22" cy="22" r="3.5" fill="#5BEC6A"/>
                    </svg>
                    <span class="text-lg font-semibold text-[#303030] tracking-tight">Selzee</span>
                </Link>
            </div>

            <!-- Card -->
            <div class="bg-white rounded-xl border border-[#e1e3e5] shadow-sm p-6 sm:p-8">
                <slot />
            </div>

            <!-- Footer -->
            <p class="text-center text-xs text-[#8c9196] mt-6">&copy; {{ new Date().getFullYear() }} Selzee. All rights reserved.</p>
        </div>
    </div>
</template>
