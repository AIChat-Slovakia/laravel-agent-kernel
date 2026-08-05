<!--
  Sidebar account + agent menu. The trigger sits at the very bottom of the
  sidebar (below "Talk to us") and reads as a plain nav row (transparent, hover
  tint only) with a double-arrow affordance. Clicking it opens an upward popover
  that carries: the signed-in user (avatar/name/email), the agent switcher (the
  only way to change agents), and account actions - Settings, Billing, Support
  (opens Crisp) and Log out. Picking an agent navigates to its Chat.

  Collapsed rail: the trigger becomes a centered avatar chip with a tiny
  "Account" label (matching the rail's other items), and the popover flies out
  to the right at a fixed width - so Settings / Billing / switch agent / log
  out stay reachable without expanding the sidebar.
-->
<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { ChevronsUpDown, Check, Settings, CreditCard, LifeBuoy, LogOut } from 'lucide-vue-next';
import { Tooltip, TooltipTrigger, TooltipContent } from '@/Components/ui/tooltip';

const props = defineProps({
    // When true the rail is the thin collapsed rail: show a compact trigger and
    // fly the popover out to the right instead of filling the row width.
    collapsed: { type: Boolean, default: false },
});

const page = usePage();
const agents = computed(() => page.props.sidebar_employees ?? []);
const user = computed(() => page.props.auth?.user ?? null);

const currentId = computed(() => {
    let routeId = null;
    try { routeId = route().params?.employee ?? null; } catch (e) { routeId = null; }
    return routeId ?? agents.value[0]?.id ?? null;
});
const selected = computed(() => agents.value.find(a => a.id === currentId.value) ?? null);

// Google profile photo when we have one (auth.user.avatar_url); otherwise a
// pink initials chip derived from the name.
const initials = computed(() => {
    const n = (user.value?.name ?? '').trim();
    if (!n) return '?';
    const parts = n.split(/\s+/);
    return (parts[0][0] + (parts[1]?.[0] ?? '')).toUpperCase();
});

const open = ref(false);
const rootEl = ref(null);

function go(id) {
    open.value = false;
    if (id !== currentId.value) router.visit(route('employees.chat', id));
}
function navigate(name) {
    open.value = false;
    router.visit(route(name));
}
function support() {
    open.value = false;
    openCrisp();
}
function logout() {
    open.value = false;
    router.post(route('logout'));
}

function onDocClick(e) {
    if (rootEl.value && !rootEl.value.contains(e.target)) open.value = false;
}
onMounted(() => document.addEventListener('click', onDocClick));
onBeforeUnmount(() => document.removeEventListener('click', onDocClick));
</script>

<template>
    <div ref="rootEl" class="relative select-none">
        <!-- Trigger (expanded) - plain row: no dot, no border, hover tint only. -->
        <button
            v-if="!collapsed"
            type="button"
            @click="open = !open"
            class="w-full flex items-center justify-between gap-2 px-3 h-10 rounded-[10px] text-white/60 hover:bg-white/10 hover:text-white transition-colors"
        >
            <span class="block truncate text-[13px] font-semibold text-left">{{ selected?.name ?? 'No agents' }}</span>
            <ChevronsUpDown class="h-4 w-4 shrink-0" />
        </button>

        <!-- Trigger (collapsed rail) - centered avatar chip; label lives in the tooltip. -->
        <Tooltip v-else>
        <TooltipTrigger as-child>
        <button
            type="button"
            @click="open = !open"
            aria-label="Account menu"
            class="w-full flex items-center justify-center px-1 h-10 rounded-[10px] text-white/60 hover:bg-white/10 hover:text-white transition-colors"
        >
            <img
                v-if="user?.avatar_url"
                :src="user.avatar_url" alt=""
                class="h-6 w-6 rounded-full object-cover shrink-0"
            />
            <span
                v-else
                class="h-6 w-6 rounded-full shrink-0 flex items-center justify-center text-[10px] font-bold text-white/90"
                style="background:rgba(255,255,255,0.14);"
            >{{ initials }}</span>
        </button>
        </TooltipTrigger>
        <TooltipContent side="right">Account</TooltipContent>
        </Tooltip>

        <!-- Popover opens upward. Expanded: fills the row width. Collapsed: a
             fixed-width flyout anchored to the rail's left edge. -->
        <div
            v-if="open"
            class="absolute z-50 bottom-full mb-2 rounded-[12px] overflow-hidden"
            :class="collapsed ? 'left-0 w-[240px]' : 'left-0 right-0'"
            style="background:#1f2024; border:1px solid rgba(255,255,255,0.12); box-shadow:0 -12px 34px rgba(0,0,0,0.45);"
        >
            <!-- Signed-in user -->
            <div class="flex items-center gap-3 px-3.5 py-3">
                <img
                    v-if="user?.avatar_url"
                    :src="user.avatar_url" alt=""
                    class="h-9 w-9 rounded-full object-cover shrink-0"
                />
                <span
                    v-else
                    class="h-9 w-9 rounded-full shrink-0 flex items-center justify-center text-[13px] font-bold text-white"
                    style="background:#ec4899;"
                >{{ initials }}</span>
                <span class="min-w-0">
                    <span class="block truncate text-[13px] font-bold text-white leading-tight">{{ user?.name }}</span>
                    <span class="block truncate text-[12px] text-white/50 leading-tight">{{ user?.email }}</span>
                </span>
            </div>

            <div class="border-t border-white/10" />

            <!-- Agents -->
            <div class="px-3.5 pt-2.5 pb-1 text-[11px] font-semibold uppercase tracking-[0.08em] text-white/40">Agents</div>
            <div class="max-h-[200px] overflow-auto pb-1">
                <button
                    v-for="agent in agents"
                    :key="agent.id"
                    type="button"
                    @click="go(agent.id)"
                    class="w-full flex items-center gap-2.5 px-3.5 py-2 text-left hover:bg-white/[0.08] transition-colors"
                >
                    <span class="block truncate text-[13px] font-semibold text-white leading-tight flex-1">{{ agent.name }}</span>
                    <Check v-if="agent.id === currentId" class="h-4 w-4 shrink-0" style="color:#ec4899;" />
                </button>
                <div v-if="agents.length === 0" class="px-3.5 py-2 text-[13px] text-white/50">No agents yet.</div>
            </div>

            <div class="border-t border-white/10" />

            <!-- Account actions -->
            <button type="button" @click="navigate('settings.index')" class="w-full flex items-center gap-3 px-3.5 py-2.5 text-left text-[13px] font-medium text-white/80 hover:bg-white/[0.08] hover:text-white transition-colors">
                <Settings class="h-4 w-4 shrink-0 text-white/60" /><span>Settings</span>
            </button>
            <button type="button" @click="navigate('billing.index')" class="w-full flex items-center gap-3 px-3.5 py-2.5 text-left text-[13px] font-medium text-white/80 hover:bg-white/[0.08] hover:text-white transition-colors">
                <CreditCard class="h-4 w-4 shrink-0 text-white/60" /><span>Billing &amp; usage</span>
            </button>
            <button type="button" @click="support" class="w-full flex items-center gap-3 px-3.5 py-2.5 text-left text-[13px] font-medium text-white/80 hover:bg-white/[0.08] hover:text-white transition-colors">
                <LifeBuoy class="h-4 w-4 shrink-0 text-white/60" /><span>Support &amp; feedback</span>
            </button>

            <div class="border-t border-white/10" />

            <button type="button" @click="logout" class="w-full flex items-center gap-3 px-3.5 py-2.5 text-left text-[13px] font-medium text-white/80 hover:bg-white/[0.08] hover:text-white transition-colors">
                <LogOut class="h-4 w-4 shrink-0 text-white/60" /><span>Log out</span>
            </button>
        </div>
    </div>
</template>
