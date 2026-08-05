<!--
  Admin users directory. Entry point for impersonation ("log in as").
  Lives inside the shared AuthenticatedLayout shell. Brutalist `.dash-*` kit.
-->
<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import { UserCog } from 'lucide-vue-next';

const props = defineProps({
    users: { type: Object, required: true },
    filters: { type: Object, default: () => ({ q: '' }) },
});

const search = ref(props.filters.q ?? '');
let debounce = null;

watch(search, (value) => {
    clearTimeout(debounce);
    debounce = setTimeout(() => {
        router.get(route('admin.users'), { q: value }, {
            preserveState: true,
            replace: true,
            preserveScroll: true,
        });
    }, 300);
});

const impersonating = ref(null);

function impersonate(user) {
    if (impersonating.value) return;
    if (!window.confirm(`Log in as ${user.email}? Every action is logged.`)) return;
    impersonating.value = user.id;
    router.post(route('admin.impersonate.take', user.id), {}, {
        onFinish: () => { impersonating.value = null; },
    });
}

const shortId = (id) => (id ? String(id).substring(0, 8) : '');
const formatDate = (iso) => (iso ? new Date(iso).toLocaleDateString() : '-');
</script>

<template>
    <Head title="Users" />

    <AuthenticatedLayout>
        <div class="p-6 sm:p-8">
            <header class="pb-5" style="border-bottom:1px solid #000;">
                <div class="flex items-center justify-between gap-4">
                    <h1 class="dash-h1">Users</h1>
                    <Link :href="route('admin.dashboard')" class="dash-btn dash-btn--ghost dash-btn--sm">← Admin</Link>
                </div>
                <p class="dash-sub mt-2 max-w-2xl">Search users and impersonate them for support. Every impersonation is logged.</p>
            </header>

            <div class="mt-6 mb-4 max-w-md">
                <label class="dash-label">Search</label>
                <input
                    v-model="search"
                    type="search"
                    placeholder="email, name or brand…"
                    class="dash-select w-full"
                />
            </div>

            <div class="dash-card overflow-x-auto">
                <table class="w-full text-[14px]">
                    <thead>
                        <tr class="text-left text-[11px] uppercase tracking-[0.1em] font-['JetBrains_Mono'] text-[#888]" style="border-bottom:1px solid #000;">
                            <th class="p-3">User</th>
                            <th class="p-3">Brand</th>
                            <th class="p-3">Joined</th>
                            <th class="p-3 text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="users.data.length === 0">
                            <td colspan="4" class="p-6 text-center text-[#888]">No users match “{{ filters.q }}”.</td>
                        </tr>
                        <tr v-for="user in users.data" :key="user.id" style="border-bottom:1px solid #eee;">
                            <td class="p-3">
                                <div class="font-semibold truncate flex items-center gap-2">
                                    {{ user.name || '-' }}
                                    <span v-if="user.is_admin" class="dash-pill">admin</span>
                                </div>
                                <div class="text-[12px] text-[#888] truncate">{{ user.email }}</div>
                                <div class="text-[10px] text-[#bbb] font-['JetBrains_Mono']">{{ shortId(user.id) }}</div>
                            </td>
                            <td class="p-3 align-top">{{ user.brand_name || '-' }}</td>
                            <td class="p-3 align-top whitespace-nowrap">{{ formatDate(user.created_at) }}</td>
                            <td class="p-3 align-top text-right">
                                <button
                                    v-if="user.can_impersonate"
                                    type="button"
                                    @click="impersonate(user)"
                                    :disabled="impersonating === user.id"
                                    class="dash-btn dash-btn--solid dash-btn--sm inline-flex items-center gap-1.5"
                                >
                                    <UserCog class="h-4 w-4" />
                                    {{ impersonating === user.id ? 'Starting…' : 'Impersonate' }}
                                </button>
                                <span v-else class="text-[12px] text-[#bbb]">-</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Pagination -->
            <div v-if="users.links && users.links.length > 3" class="flex flex-wrap gap-1 mt-4">
                <component
                    :is="link.url ? Link : 'span'"
                    v-for="(link, i) in users.links"
                    :key="i"
                    :href="link.url || undefined"
                    preserve-scroll
                    class="px-3 py-1.5 text-[12px] font-['JetBrains_Mono']"
                    :style="link.active ? { background:'#000', color:'#fff', border:'1px solid #000' } : { background:'#fff', color: link.url ? '#000' : '#bbb', border:'1px solid #000' }"
                    v-html="link.label"
                />
            </div>
        </div>
    </AuthenticatedLayout>
</template>
