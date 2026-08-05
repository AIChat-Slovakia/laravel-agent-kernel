<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import UpdateProfileInformationForm from '@/Pages/Profile/Partials/UpdateProfileInformationForm.vue';
import UpdatePasswordForm from '@/Pages/Profile/Partials/UpdatePasswordForm.vue';
import SettingsTabs from '@/Components/SettingsTabs.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

defineProps({
    mustVerifyEmail: Boolean,
    status: String,
    hasPassword: {
        type: Boolean,
        default: true,
    },
});

const page = usePage();
const isAdmin = computed(() => page.props.auth?.user?.is_admin === true);
</script>

<template>
    <Head title="Settings" />

    <AuthenticatedLayout>
        <div class="p-6 sm:p-8">
            <header class="pb-5" style="border-bottom:1px solid #e5e7eb;">
                <h1 class="dash-h1">Settings</h1>
                <p class="dash-sub mt-2 max-w-2xl">Manage your account, billing, and usage.</p>
            </header>

            <div class="mt-6">
                <SettingsTabs active="account" />
            </div>

            <!-- Account -->
            <div class="space-y-6">
                <div class="dash-card p-6">
                    <UpdateProfileInformationForm
                        :must-verify-email="mustVerifyEmail"
                        :status="status"
                    />
                </div>

                <div class="dash-card p-6">
                    <UpdatePasswordForm :has-password="hasPassword" />
                </div>

                <div v-if="isAdmin" class="dash-card p-6">
                    <AdminResetAccountSection />
                </div>

                <div class="dash-card p-6">
                    <section class="space-y-4">
                        <header>
                            <h2 class="dash-h2">Log out</h2>
                            <p class="dash-sub mt-1">Sign out of your account on this device.</p>
                        </header>
                        <Link :href="route('logout')" method="post" as="button" class="dash-btn dash-btn--danger">
                            Log out
                        </Link>
                    </section>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
