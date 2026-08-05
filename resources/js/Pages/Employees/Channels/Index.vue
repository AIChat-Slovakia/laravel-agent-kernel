<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { ChevronLeft } from 'lucide-vue-next';

defineProps({
    employee: { type: Object, required: true },
    channels: { type: Array, default: () => [] },
});
</script>

<template>
    <Head :title="`Channels · ${employee.name}`" />

    <AuthenticatedLayout>
        <div class="p-6 sm:p-8">
            <div>


                <header class="pb-5 mb-6" style="border-bottom:1px solid #000;">
                    <h1 class="dash-h1">Channels</h1>
                    <p class="dash-sub mt-2">
                        Manage where {{ employee.name }} can be reached and how it responds in each channel.
                    </p>
                </header>

                <div class="space-y-4">
                    <div
                        v-for="channel in channels"
                        :key="channel.provider"
                        class="dash-card flex items-center gap-3 p-5"
                    >
                        <div class="min-w-0">
                            <div class="font-bold text-[15px]">{{ channel.label }}</div>
                            <div class="mt-2">
                                <span v-if="channel.default" class="dash-pill">
                                    <span class="dash-dot" style="background:#ec4899;"></span>Default
                                </span>
                                <span v-else-if="channel.connected" class="dash-pill">
                                    <span class="dash-dot" style="background:#22c55e;"></span>Connected
                                </span>
                                <span v-else class="dash-pill">
                                    <span class="dash-dot" style="background:#9ca3af;"></span>Not connected
                                </span>
                            </div>
                        </div>
                        <Link
                            :href="channel.manage_route"
                            class="ml-auto shrink-0 dash-btn dash-btn--ghost dash-btn--sm"
                        >Manage &rarr;</Link>
                    </div>
                </div>

            </div>
        </div>
    </AuthenticatedLayout>
</template>
