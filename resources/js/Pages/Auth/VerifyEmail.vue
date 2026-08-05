<script setup>
import { computed } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import GuestLayout from '@/Layouts/GuestLayout.vue';

const props = defineProps({
    status: String,
});

const form = useForm({});

const submit = () => {
    form.post(route('verification.send'));
};

const verificationLinkSent = computed(
    () => props.status === 'verification-link-sent',
);
</script>

<template>
    <Head title="Verify Email" />

    <GuestLayout>
        <div class="space-y-5">
            <div class="mb-6">
                <h2 class="text-[20px] font-bold text-[#1a1a1a] tracking-[-0.02em]">Check your email</h2>
                <p class="text-[#888] text-[13px] mt-1 leading-relaxed">
                    We sent a verification link to your email. Click it to activate your account.
                </p>
            </div>

            <div v-if="verificationLinkSent" class="rounded-lg bg-emerald-50 border border-emerald-200 px-3.5 py-2.5 text-[13px] text-emerald-700">
                A new verification link has been sent.
            </div>

            <form @submit.prevent="submit">
                <button
                    type="submit"
                    :disabled="form.processing"
                    class="btn btn-primary w-full"
                >
                    <svg v-if="form.processing" class="animate-spin h-4 w-4" fill="none" viewBox="0 0 24 24">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                    </svg>
                    <span>{{ form.processing ? 'Sending...' : 'Resend verification email' }}</span>
                </button>
            </form>

            <p class="text-center text-[13px] text-[#888] pt-1">
                <Link
                    :href="route('logout')"
                    method="post"
                    as="button"
                    class="text-[#1a1a1a] hover:text-[#555] font-medium transition-colors duration-200 underline underline-offset-2"
                >Log out</Link>
            </p>
        </div>
    </GuestLayout>
</template>
