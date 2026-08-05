<script setup>
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({
    // False for passwordless accounts (Slack / magic-link / Shopify), where
    // this form sets a password for the first time.
    hasPassword: {
        type: Boolean,
        default: true,
    },
});

const passwordInput = ref(null);
const currentPasswordInput = ref(null);

const form = useForm({
    current_password: '',
    password: '',
    password_confirmation: '',
});

const updatePassword = () => {
    form.put(route('password.update'), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
        onError: () => {
            if (form.errors.password) {
                form.reset('password', 'password_confirmation');
                passwordInput.value.focus();
            }
            if (form.errors.current_password) {
                form.reset('current_password');
                currentPasswordInput.value?.focus();
            }
        },
    });
};
</script>

<template>
    <section>
        <header>
            <h2 class="text-lg font-semibold text-[#1a1a1a]">{{ hasPassword ? 'Update Password' : 'Set a Password' }}</h2>
            <p class="mt-1 text-[13px] text-[#888]">
                <template v-if="hasPassword">Ensure your account is using a long, random password to stay secure.</template>
                <template v-else>Your account doesn’t have a password yet. Set one to sign in with your email and password.</template>
            </p>
        </header>

        <form @submit.prevent="updatePassword" class="mt-6 space-y-5">
            <div v-if="hasPassword">
                <label for="current_password" class="dash-label">Current password</label>
                <input
                    id="current_password"
                    ref="currentPasswordInput"
                    v-model="form.current_password"
                    type="password"
                    autocomplete="current-password"
                    class="dash-input"
                    placeholder="••••••••"
                />
                <Transition
                    enter-active-class="transition ease-[cubic-bezier(0.16,1,0.3,1)] duration-200"
                    enter-from-class="opacity-0 -translate-y-1"
                    enter-to-class="opacity-100 translate-y-0"
                >
                    <p v-if="form.errors.current_password" class="mt-1.5 text-[13px] text-red-500">{{ form.errors.current_password }}</p>
                </Transition>
            </div>

            <div>
                <label for="password" class="dash-label">New password</label>
                <input
                    id="password"
                    ref="passwordInput"
                    v-model="form.password"
                    type="password"
                    autocomplete="new-password"
                    class="dash-input"
                    placeholder="••••••••"
                />
                <Transition
                    enter-active-class="transition ease-[cubic-bezier(0.16,1,0.3,1)] duration-200"
                    enter-from-class="opacity-0 -translate-y-1"
                    enter-to-class="opacity-100 translate-y-0"
                >
                    <p v-if="form.errors.password" class="mt-1.5 text-[13px] text-red-500">{{ form.errors.password }}</p>
                </Transition>
            </div>

            <div>
                <label for="password_confirmation" class="dash-label">Confirm password</label>
                <input
                    id="password_confirmation"
                    v-model="form.password_confirmation"
                    type="password"
                    autocomplete="new-password"
                    class="dash-input"
                    placeholder="••••••••"
                />
                <Transition
                    enter-active-class="transition ease-[cubic-bezier(0.16,1,0.3,1)] duration-200"
                    enter-from-class="opacity-0 -translate-y-1"
                    enter-to-class="opacity-100 translate-y-0"
                >
                    <p v-if="form.errors.password_confirmation" class="mt-1.5 text-[13px] text-red-500">{{ form.errors.password_confirmation }}</p>
                </Transition>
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
