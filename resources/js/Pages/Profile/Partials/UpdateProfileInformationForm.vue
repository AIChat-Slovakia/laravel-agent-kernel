<script setup>
import { Link, useForm, usePage } from '@inertiajs/vue3';

defineProps({
    mustVerifyEmail: {
        type: Boolean,
    },
    status: {
        type: String,
    },
});

const user = usePage().props.auth.user;

const form = useForm({
    name: user.name,
    email: user.email,
});
</script>

<template>
    <section>
        <header>
            <h2 class="dash-h2">Profile Information</h2>
            <p class="dash-sub mt-1">
                Update your account's profile information and email address.
            </p>
        </header>

        <form @submit.prevent="form.patch(route('profile.update'))" class="mt-6 space-y-5">
            <div>
                <label for="name" class="dash-label">Name</label>
                <input
                    id="name"
                    type="text"
                    v-model="form.name"
                    required
                    autofocus
                    autocomplete="name"
                    class="dash-input"
                />
                <Transition
                    enter-active-class="transition ease-[cubic-bezier(0.16,1,0.3,1)] duration-200"
                    enter-from-class="opacity-0 -translate-y-1"
                    enter-to-class="opacity-100 translate-y-0"
                >
                    <p v-if="form.errors.name" class="mt-1.5 text-[13px] text-red-500">{{ form.errors.name }}</p>
                </Transition>
            </div>

            <div>
                <label for="email" class="dash-label">Email</label>
                <input
                    id="email"
                    type="email"
                    v-model="form.email"
                    required
                    autocomplete="username"
                    class="dash-input"
                />
                <Transition
                    enter-active-class="transition ease-[cubic-bezier(0.16,1,0.3,1)] duration-200"
                    enter-from-class="opacity-0 -translate-y-1"
                    enter-to-class="opacity-100 translate-y-0"
                >
                    <p v-if="form.errors.email" class="mt-1.5 text-[13px] text-red-500">{{ form.errors.email }}</p>
                </Transition>
            </div>

            <div v-if="user.brand_url">
                <label for="brand_url" class="dash-label">Brand</label>
                <input
                    id="brand_url"
                    type="text"
                    :value="user.brand_name ? `${user.brand_name} (${user.brand_url})` : user.brand_url"
                    readonly
                    disabled
                    class="dash-input cursor-not-allowed opacity-70"
                />
                <p class="mt-1.5 text-[13px] text-[#777]">
                    Set during onboarding. Contact support to change your brand.
                </p>
            </div>

            <div v-if="mustVerifyEmail && user.email_verified_at === null">
                <p class="text-[13px] text-[#555]">
                    Your email address is unverified.
                    <Link
                        :href="route('verification.send')"
                        method="post"
                        as="button"
                        class="text-[#1a1a1a] underline underline-offset-2 hover:text-[#555] font-medium transition-colors duration-200"
                    >
                        Click here to re-send the verification email.
                    </Link>
                </p>

                <div
                    v-show="status === 'verification-link-sent'"
                    class="mt-2 rounded-lg bg-emerald-50 border border-emerald-200 px-3.5 py-2.5 text-[13px] text-emerald-700"
                >
                    A new verification link has been sent to your email address.
                </div>
            </div>

            <div class="flex items-center gap-4">
                <button type="submit" :disabled="form.processing" class="dash-btn dash-btn--solid">
                    <svg v-if="form.processing" class="animate-spin h-4 w-4" fill="none" viewBox="0 0 24 24">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                    </svg>
                    <span>{{ form.processing ? 'Saving...' : 'Save' }}</span>
                </button>

                <Transition
                    enter-active-class="transition ease-[cubic-bezier(0.16,1,0.3,1)] duration-200"
                    enter-from-class="opacity-0"
                    leave-active-class="transition ease-[cubic-bezier(0.16,1,0.3,1)] duration-200"
                    leave-to-class="opacity-0"
                >
                    <p v-if="form.recentlySuccessful" class="text-[13px] text-emerald-600">Saved.</p>
                </Transition>
            </div>
        </form>
    </section>
</template>
