<!--
  Authenticated app shell - "Classic Console" (graphite + pink, brutalist).
  Agent-first: the sidebar's primary nav is the current agent's sections, FLAT -
  no groups, no chevrons, no nesting (ENG-968/ENG-960):
  Chat · Research · Concept ideas · Content · Creators · My brand.
  The shell already collapses to a 76px rail by default and Chat force-collapses
  it, so a group would nest an accordion inside nav that is already hidden.
  Connectors, Automations, Model and Billing & usage live in Settings.
  The agent picker (expanded rail only) is the only way to switch agents.
-->
<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';
import {
    PanelLeftClose, PanelLeftOpen, PhoneCall, Shield, Gift, Zap,
    MessageSquare, Telescope, Target, Clapperboard, Users, X, Sparkles,
    SquarePen, Loader2, MoreHorizontal, Clock, Share, Lightbulb,
} from 'lucide-vue-next';
import { DropdownMenuRoot, DropdownMenuTrigger, DropdownMenuPortal, DropdownMenuContent, DropdownMenuItem } from 'radix-vue';
import ScheduleModal from '@/Pages/Employees/Partials/ScheduleModal.vue';
import FlashMessages from '@/Components/FlashMessages.vue';
import IntegrationErrorBanner from '@/Components/IntegrationErrorBanner.vue';
import AgentPicker from '@/Components/AgentPicker.vue';
import axios from 'axios';
import { Toaster } from '@/Components/ui/toast';
import { TooltipProvider, Tooltip, TooltipTrigger, TooltipContent } from '@/Components/ui/tooltip';
import { dispatchStore, acknowledgeDispatches } from '@/composables/useAgentDispatch';

const page = usePage();

// Support inbox: load the Crisp widget on the authenticated shell (every
// logged-in page; onboarding uses its own layout so it's excluded). Idempotent.
onMounted(() => loadCrisp(page.props.crisp_website_id, page.props.auth?.user));
const bookCallUrl = 'https://cal.com/leadalf/winning-ads';
const affiliateUrl = 'https://selzee.com/partners';

const agents = computed(() => page.props.sidebar_employees ?? []);

const current = (pattern) => {
    try { return route().current(pattern); } catch (e) { return false; }
};
// Current agent = the one in the route, else the first agent (so the agent
// sections still have a target on account-level pages like Billing/Settings).
const currentAgentId = computed(() => {
    let routeId = null;
    try { routeId = route().params?.employee ?? null; } catch (e) { routeId = null; }
    return routeId ?? agents.value[0]?.id ?? null;
});

// Work review is Research plus its sibling pages on the same route (`?view=`):
// analysis / concepts / content / creators. A bare /home (or any unknown view) is
// Research; the retired `studio`, `ads` and `social-posts` views redirect
// server-side (`ads`/`social-posts` → `content`, ENG-968).
//
// ⚠️ This list decides which ROW HIGHLIGHTS, and it is a second copy of a vocabulary
// `WorkReview.vue` owns (`VIEW_KINDS`). A view missing from it does not error — it just
// resolves to `research`, so the new row never lights up while the page under it is
// correct. That is why `analysis` had to land here in the same change as the row itself
// (ENG-971).
const HOME_VIEWS = ['research', 'analysis', 'concepts', 'content', 'creators'];
const homeView = computed(() => {
    void page.url;
    try {
        const v = new URL(page.url, 'http://x').searchParams.get('view');
        return HOME_VIEWS.includes(v) ? v : 'research';
    } catch (e) { return 'research'; }
});
const homeActive = (v) => current('employees.home') && homeView.value === v;

// Per-kind deliverable counts for the nav badges (null for the legacy VM-KB
// cohort → no badges). Concepts are auto-produced by the first plan, so while
// none exist its badge shows a loader instead of a hard 0.
const counts = computed(() => page.props.sidebar_counts ?? null);
const badgeFor = (...kindKeys) => (counts.value
    ? kindKeys.reduce((sum, k) => sum + (counts.value[k] ?? 0), 0)
    : null);

// Sidebar "Get started" todo (ENG onboarding nudge). Null for the legacy VM
// cohort. It replaces the footer trio (Talk to us / Earn rewards / Upgrade)
// until the user finishes all three items (auto-dismiss) or dismisses it
// (per-user, permanent) - then the buttons return.
const todo = computed(() => page.props.onboarding_todo ?? null);
const todoAllDone = computed(() => !!todo.value
    && todo.value.creators_done && todo.value.concepts_done && todo.value.ads_done);
const todoActive = computed(() => !!todo.value && !todo.value.dismissed && !todoAllDone.value);

const agentTabs = computed(() => {
    const id = currentAgentId.value;
    if (!id) return [];
    return [
        {
            label: 'Chat', icon: MessageSquare, href: route('employees.chat', id),
            active: current('employees.chat'), tour: 'nav-chat',
            // Right-side split action: jump straight into a fresh thread. The
            // main link opens the last chat (the server default).
            newChatHref: route('employees.chat', { employee: id, new: 1 }),
        },
        { label: 'Research',     icon: Telescope,    href: route('employees.home', { employee: id, view: 'research' }),     active: homeActive('research'),     tour: 'nav-research', section: 'research' },
        // Analysis sits between Research and Concept ideas — the pipeline's own order,
        // research → finding/angle → concept → content (ENG-960's decision of record).
        // Shipped WITH its page (ENG-971): `?view=analysis` had no entry in `VIEW_KINDS`
        // before it, and an unmatched view falls back to Research — so this row would have
        // rendered the Research page while reading as active, with nothing logged.
        //
        // Badged on findings, not angles: the findings are the free half (ADR-0011 §2), so
        // the number the row shows is a number the user can actually go and read.
        //
        // Deliberately WITHOUT a `section`, so it carries no ⋮ kebab. Both kebab items are
        // section-scoped mechanisms that do not exist for this surface yet — `ShareScope`
        // has no `insight` scope and `FrequencyJobMap` no `insight` job — and a control
        // that opens a modal for a scope nothing serves is worse than no control.
        { label: 'Analysis',     icon: Lightbulb,    href: route('employees.home', { employee: id, view: 'analysis' }),     active: homeActive('analysis'),     count: badgeFor('insight') },
        {
            label: 'Concept ideas', icon: Target, href: route('employees.home', { employee: id, view: 'concepts' }),
            active: homeActive('concepts'), tour: 'nav-concepts',
            count: badgeFor('concept'),
            loading: counts.value != null && (counts.value.concept ?? 0) === 0,
            section: 'concept',
        },
        // Ads and Social posts merged into one Content row (ENG-968). The badge SUMS
        // the two counts, which is only honest because both are our own output:
        // `sidebar_counts` narrows `ad` to `origin=draft`, and `social-post` has no
        // observed half at all (a competitor's post is an `organic-post`). Summing an
        // unnarrowed `ad` would add competitor research to a deliverable count.
        { label: 'Content',      icon: Clapperboard, href: route('employees.home', { employee: id, view: 'content' }),      active: homeActive('content'),      count: badgeFor('ad', 'social-post'), section: 'content' },
        { label: 'Creators',     icon: Users,        href: route('employees.home', { employee: id, view: 'creators' }),     active: homeActive('creators'),     count: badgeFor('sourced-creator'), section: 'sourced-creator' },
        { label: 'My brand',     icon: Sparkles,     href: route('brand.index'),                                            active: current('brand.*') },
    ];
});

// ── Row ⋮ : Frequency + Share ────────────────────────────────────────────────
// The four output rows carry a hover kebab with the two things you can do to a
// whole section: change how often Selzee produces it, and share it with someone
// who has no account. Both used to live in the Research page's inner tree; they
// belong here because they are properties of the SECTION, not of whichever folder
// happens to be open.
//
// Only rows with a `section` get one, so Chat and My brand have none. The kebab
// reveals on hover (and is permanently visible on touch, where there is no hover
// to reveal it) and appears in the expanded rail only — the 76px rail has no room
// beside an icon, and the count badge already sits in that corner.
const frequencyJobs = computed(() => page.props.frequency_jobs ?? null);

// Which automation a row's Frequency edits. Research opens the tabbed modal over
// all of its streams; the others are one job each.
//
// Content owns the `ads` job and ONLY the ads job: nothing writes social posts on
// a schedule, so the merged row's Frequency governs half of what the row shows.
// The modal says that in as many words (ScheduleModal's `content` blurb) - a
// control that silently covers part of a surface is worse than the honest gap the
// old Social posts row had.
const ROW_JOB_KEY = { concept: 'concepts', content: 'ads', 'sourced-creator': 'creators' };

function researchHasJobs() {
    const jobs = frequencyJobs.value ?? {};
    return Object.keys(jobs).some((k) => k.startsWith('competitor:'))
        || !!jobs['own-brand'] || !!jobs.trend || !!jobs.customer;
}
function hasFrequency(tab) {
    if (!tab.section || !frequencyJobs.value) return false;
    if (tab.section === 'research') return researchHasJobs();
    const key = ROW_JOB_KEY[tab.section];
    return !!key && !!frequencyJobs.value[key];
}
function hasKebab(tab) {
    // Share is always offerable on a section row: whether there is anything TO
    // share is the modal's question (and the server's), not the menu's.
    return !!tab.section && !!currentAgentId.value;
}

const hoverRow = ref('');
const openMenuRow = ref('');
// Touch devices get a permanently visible ⋮ — there is no hover event to reveal
// it, and a long-press menu is not a thing anyone would find.
const isTouch = ref(false);
onMounted(() => {
    try { isTouch.value = window.matchMedia('(hover: none)').matches; } catch { isTouch.value = false; }
});
const showKebab = (tab) => hasKebab(tab)
    && sidebarOpen.value
    && (isTouch.value || hoverRow.value === tab.label || openMenuRow.value === tab.label);

// The open modal, and which row opened it.
const shareFor = ref(null);        // { section, label }
const freqFor = ref(null);         // { section, label }
const linksOpen = ref(false);
// Remembered so "Manage links" can hand you back to the Share modal you came
// from. Null when the links list was opened directly (there is nowhere back to).
const shareFrom = ref(null);

const currentAgent = computed(() => agents.value.find((a) => a.id === currentAgentId.value)
    ?? (currentAgentId.value ? { id: currentAgentId.value } : null));

function openShare(tab) { shareFor.value = { section: tab.section, label: tab.label }; }
function openFrequency(tab) { freqFor.value = { section: tab.section, label: tab.label }; }
function onScheduleSaved() {
    // Re-read only the automations, so a cadence change is reflected without
    // reloading whatever page the user is on.
    router.reload({ only: ['frequency_jobs'], preserveScroll: true, preserveState: true });
}

// While the Concepts badge is in its loading state, keep the counts fresh from
// any page (the first plan produces concepts while the user is elsewhere, e.g.
// finishing the tour in Chat). Light: one lazy-prop partial reload per 20s,
// capped, and dropped the moment a concept lands (or counts are unavailable).
const COUNTS_POLL_MS = 20000;
const COUNTS_MAX_POLLS = 90;
let countsTimer = null;
let countsPolls = 0;
const conceptsPending = computed(() => counts.value != null && (counts.value.concept ?? 0) === 0);
// Poll while concepts are still landing OR while the onboarding todo is active,
// so the nav badges track the agent's background work (finding creators /
// drafting an ad) and the todo prop stays fresh - completion itself is gated on
// the user visiting each item's page (see the seen watcher below), so the poll
// surfaces those counts but never auto-completes an item.
const shouldPoll = computed(() => conceptsPending.value || todoActive.value);
function syncCountsPoll(on) {
    if (on && !countsTimer) {
        countsTimer = setInterval(() => {
            if (++countsPolls > COUNTS_MAX_POLLS) { syncCountsPoll(false); return; }
            router.reload({ only: ['sidebar_counts', 'onboarding_todo'], preserveScroll: true, preserveState: true });
        }, COUNTS_POLL_MS);
    } else if (!on && countsTimer) {
        clearInterval(countsTimer);
        countsTimer = null;
    }
}
watch(shouldPoll, (on) => syncCountsPoll(on), { immediate: true });

// Complete a todo item the moment the user lands on its page. An item never
// completes before its page is visited: the visit is the trigger, and the
// server stamps the latch only when that item's condition is already met (>= 5
// creators / concepts exist / a draft ad exists) - so it's safe to fire on
// every visit. We track which (agent, item) pairs we've already POSTed so we
// don't re-hit the server on each navigation within a session.
//
// Keyed by VIEW, not by item name: the third item is `ads` server-side (the latch
// column is `todo_ads_done_at`) while the page it lives on is now `content`
// (ENG-968). Without the indirection the item could never complete - nobody can
// land on `?view=ads` any more, it 301s away.
const TODO_ITEM_FOR_VIEW = { creators: 'creators', concepts: 'concepts', content: 'ads' };
const todoSeenSent = new Set();
watch([todoActive, homeView, currentAgentId], () => {
    if (!todoActive.value || !current('employees.home')) return;
    const item = TODO_ITEM_FOR_VIEW[homeView.value];
    if (!item || todo.value?.[`${item}_done`]) return;
    const id = currentAgentId.value;
    if (!id) return;
    const key = `${id}:${item}`;
    if (todoSeenSent.has(key)) return;
    todoSeenSent.add(key);
    axios.post(route('employees.onboarding-todo.seen', { employee: id, item }))
        .then(() => router.reload({ only: ['onboarding_todo'], preserveScroll: true, preserveState: true }))
        .catch(() => { todoSeenSent.delete(key); /* retry on a later trigger */ });
}, { immediate: true });

// Background card-action dispatches (ENG-546): a Chat-icon unread badge, a
// primary-color floating card (top-right), and the completion toast/chime
// (raised in the composable). The card opens when a dispatch's turn begins -
// once we have its conversation id - and closes after 8s (long enough to click
// its "View task in chat" deep link).
const dispatch = dispatchStore();
const popupOpen = ref(false);
let popupTimer = null;
watch(() => dispatch.startedAt, (t) => {
    if (!t) return;
    popupOpen.value = true;
    if (popupTimer) clearTimeout(popupTimer);
    popupTimer = setTimeout(() => { popupOpen.value = false; }, 8000);
});
// Deep link into the exact thread the dispatch spun up (falls back to the
// current agent if, unexpectedly, the dispatch didn't carry its employee id).
const taskChatHref = computed(() => {
    const eid = dispatch.lastEmployeeId ?? currentAgentId.value;
    const cid = dispatch.lastConversationId;
    if (!eid || !cid) return null;
    try { return route('employees.chat', { employee: eid, conversation: cid }); }
    catch (e) { return null; }
});
function closePopup() { popupOpen.value = false; if (popupTimer) clearTimeout(popupTimer); }
// Clear the unread badge whenever the user is on the chat page.
const chatActive = computed(() => { void page.url; return current('employees.chat'); });
watch(chatActive, (on) => { if (on) acknowledgeDispatches(); }, { immediate: true });

// Credits meter (shared globally, lazily). Battery metaphor: the bar shows
// what's LEFT of this cycle's pool (used + spendable, so bonus/manual credits
// never overflow it) and drains toward empty, shifting amber → red when low.
const creditsLeft = computed(() => page.props.credits?.spendable ?? null);
const creditsUsed = computed(() => page.props.credits?.used ?? 0);
const creditsFrac = computed(() => {
    if (creditsLeft.value === null) return null;
    const pool = creditsLeft.value + creditsUsed.value;
    if (pool <= 0) return 0;
    return Math.min(1, Math.max(0, creditsLeft.value / pool));
});
const subscribed = computed(() => page.props.credits?.subscribed ?? false);
// The Upgrade CTA drifts its gradient to draw the eye — but for a subscribed
// user that's just noise, so it goes still. It re-animates once they drop below
// 10% of the cycle's credits (a nudge to top up / move to a bigger plan).
const upgradeAnimated = computed(() =>
    !subscribed.value || (creditsFrac.value !== null && creditsFrac.value < 0.1));

// Collapsible sidebar, persisted per-browser in localStorage. Closed by
// default (empty/unparseable storage → closed), on every viewport.
const SIDEBAR_KEY = 'selzee:sidebar-open';
function readSidebarPref() {
    try { return window.localStorage.getItem(SIDEBAR_KEY) === '1'; }
    catch (e) { return false; }
}
const sidebarOpen = ref(readSidebarPref());
// True while the first-run tour force-expands the sidebar. Persistence is
// suppressed during this window so the forced-open state never clobbers the
// user's real preference in localStorage (which we restore from on tour end).
const tourForcingSidebar = ref(false);
watch(sidebarOpen, (open) => {
    if (tourForcingSidebar.value || chatForcingSidebar.value) return; // don't persist a forced state
    try { window.localStorage.setItem(SIDEBAR_KEY, open ? '1' : '0'); }
    catch (e) { /* localStorage unavailable (private mode) - non-fatal */ }
});

// Chat gets a focused canvas: entering it collapses the app nav sidebar (Chat has
// its own conversation rail), and leaving restores the user's saved preference.
// Persistence is suppressed while forcing so the real pref survives untouched
// (mirrors the tour-forcing mechanism). (UI redesign)
const chatForcingSidebar = ref(false);
watch(chatActive, (on) => {
    if (on) { chatForcingSidebar.value = true; sidebarOpen.value = false; }
    else if (chatForcingSidebar.value) { chatForcingSidebar.value = false; sidebarOpen.value = readSidebarPref(); }
}, { immediate: true });
// During the first-run tour the sidebar stays expanded so the highlighted nav
// rows show their labels. A re-mounted layout picks this up from the tour flag;
// the root-level tour host fires `tour:active` for the already-mounted layout.
// Because persistence is suppressed while forcing, the stored pref survives the
// tour untouched and is restored when it ends (a collapsed rail stays collapsed).
try { if (window.sessionStorage.getItem('selzee:tour:active') === '1') { tourForcingSidebar.value = true; sidebarOpen.value = true; } }
catch (e) { /* non-fatal */ }
const onTourActive = (e) => {
    if (e.detail) { tourForcingSidebar.value = true; sidebarOpen.value = true; }
    else { tourForcingSidebar.value = false; sidebarOpen.value = readSidebarPref(); }
};

// Esc closes the sidebar (handy for the mobile overlay; harmless on desktop).
const onKeydown = (e) => { if (e.key === 'Escape') sidebarOpen.value = false; };
onMounted(() => {
    window.addEventListener('keydown', onKeydown);
    window.addEventListener('tour:active', onTourActive);
});
onUnmounted(() => {
    window.removeEventListener('keydown', onKeydown);
    window.removeEventListener('tour:active', onTourActive);
    syncCountsPoll(false);
});

// First-run Dashboard tour (ADR-0018) lives at the app root now
// (DashboardTourHost in app.js), not here - it must persist across the page
// tree's out-in navigation transition, which this in-template layout is part of.

// Active nav item = solid brand pink (the dashboard scheme is graphite + pink).
// A low-opacity pink tint over the near-black rail renders as a muddy plum, so
// the selected item uses the full accent to actually read as brand pink.
// Active item paints solid brand pink inline; idle items carry no inline
// bg/color so the CSS hover classes (bg tint + brighter text) can take effect -
// inline styles would otherwise win over :hover. (ENG-563)
const itemStyle = (active) => active
    ? { background: '#ec4899', color: '#fff', borderRadius: '10px' }
    : { borderRadius: '10px' };
// Idle nav rows get a hover affordance; the active (pink) row stays put.
const itemHover = (active) => active ? '' : 'text-white/60 hover:bg-white/10 hover:text-white';

// Impersonation: when an admin is "logged in as" another user, show a persistent
// banner with a way out. Null on normal sessions.
const impersonating = computed(() => page.props.auth?.impersonating ?? null);
const leavingImpersonation = ref(false);

const leaveImpersonation = () => {
    if (leavingImpersonation.value) return;
    leavingImpersonation.value = true;
    router.post(route('impersonate.leave'), {}, {
        onFinish: () => { leavingImpersonation.value = false; },
    });
};
</script>

<template>
    <TooltipProvider :delay-duration="100">
    <div class="dash min-h-screen flex" style="background:#e8e8e8;">
        <!-- Sidebar - always on-screen. Collapsed it's a thin rail (76px) with
             tiny labels under the icons; expanded it grows to 270px and reveals
             the agent picker + full labels. -->
        <aside
            class="fixed inset-y-0 left-0 z-50 shrink-0 flex flex-col text-white transition-[width]"
            :class="sidebarOpen ? 'w-[270px]' : 'w-[76px]'"
            style="background:#17181c; border-right:1px solid rgba(255,255,255,0.08);"
        >
            <!-- Header: brand (when open) + the collapse/expand toggle -->
            <div
                class="flex items-center h-14 shrink-0"
                :class="sidebarOpen ? 'justify-between px-4' : 'justify-center px-0'"
                style="border-bottom:1px solid rgba(255,255,255,0.14);"
            >
                <span v-if="sidebarOpen" class="flex items-center gap-2 min-w-0">
                    <img src="/images/selzy-logo.png" alt="Selzee" class="h-6 w-6 shrink-0" />
                    <span class="text-[15px] font-bold tracking-tight">Selzee</span>
                </span>
                <button
                    @click="sidebarOpen = !sidebarOpen"
                    :aria-label="sidebarOpen ? 'Collapse menu' : 'Expand menu'"
                    :aria-expanded="sidebarOpen"
                    class="p-2 text-white/70 hover:text-white"
                ><component :is="sidebarOpen ? PanelLeftClose : PanelLeftOpen" class="h-5 w-5" /></button>
            </div>

            <nav class="flex-1 overflow-y-auto overflow-x-hidden py-4 space-y-1" :class="sidebarOpen ? 'px-3' : 'px-2'">
                <!-- Agent sections -->
                <template v-if="agentTabs.length">
                    <div
                        v-for="tab in agentTabs" :key="tab.label"
                        class="relative"
                        @mouseenter="hoverRow = tab.label"
                        @mouseleave="hoverRow === tab.label && (hoverRow = '')"
                    >
                        <Tooltip :disabled="sidebarOpen">
                        <TooltipTrigger as-child>
                        <Link
                            :href="tab.href"
                            :data-tour="tab.tour"
                            class="w-full flex h-10 text-[12px] font-semibold uppercase tracking-[0.08em] transition-colors"
                            :class="[
                                sidebarOpen ? 'items-center gap-3 px-3' : 'items-center justify-center px-1',
                                sidebarOpen && tab.newChatHref ? 'pr-10' : '',
                                itemHover(tab.active),
                            ]"
                            :style="itemStyle(tab.active)"
                        >
                            <span class="relative flex shrink-0">
                                <component :is="tab.icon" class="h-4 w-4 shrink-0" />
                                <span
                                    v-if="tab.label === 'Chat' && dispatch.unread > 0"
                                    data-test="chat-unread"
                                    class="absolute -right-1.5 -top-1.5 h-2 w-2 rounded-full ring-2"
                                    style="background:#ec4899; --tw-ring-color:#17181c;"
                                />
                                <!-- Collapsed rail: the count / loading badge rides the icon corner. -->
                                <template v-if="!sidebarOpen">
                                    <Loader2
                                        v-if="tab.loading"
                                        class="absolute -right-2.5 -top-1.5 h-3 w-3 animate-spin"
                                        style="color:#ec4899;"
                                    />
                                    <span
                                        v-else-if="tab.count != null && tab.count > 0"
                                        class="absolute -right-2.5 -top-1.5 rounded-full px-1 text-[8.5px] leading-3 tabular-nums normal-case tracking-normal"
                                        :style="tab.active ? 'background:rgba(255,255,255,0.25);color:#fff;' : 'background:rgba(255,255,255,0.14);color:rgba(255,255,255,0.85);'"
                                    >{{ tab.count }}</span>
                                </template>
                            </span>
                            <!-- Expanded only: full label + count pill. Collapsed shows just
                                 the icon; the label lives in the hover tooltip. -->
                            <span v-if="sidebarOpen" class="flex items-center gap-2 min-w-0">
                                <span class="truncate">{{ tab.label }}</span>
                                <span
                                    v-if="tab.label === 'Chat' && dispatch.unread > 0"
                                    data-test="chat-unread"
                                    class="rounded-full px-1.5 text-[10px] leading-4"
                                    style="background:#ec4899; color:#fff;"
                                >{{ dispatch.unread }}</span>
                                <!-- The count and the ⋮ share the row's right edge, so the
                                     count SHIFTS rather than disappearing. Hiding it would
                                     flicker on every hover, and on touch — where the kebab
                                     is permanently visible — it would hide the badges for
                                     good on exactly the five rows that have numbers. -->
                                <Loader2 v-if="tab.loading" class="h-3 w-3 animate-spin shrink-0" :class="{ 'nav-count--shifted': showKebab(tab) }" style="color:#ec4899;" />
                                <span
                                    v-else-if="tab.count != null"
                                    class="rounded-full px-1.5 text-[10px] leading-4 tabular-nums normal-case tracking-normal"
                                    :class="{ 'nav-count--shifted': showKebab(tab) }"
                                    :style="tab.active ? 'background:rgba(255,255,255,0.25);color:#fff;' : 'background:rgba(255,255,255,0.1);color:rgba(255,255,255,0.7);'"
                                >{{ tab.count }}</span>
                            </span>
                        </Link>
                        </TooltipTrigger>
                        <TooltipContent v-if="!sidebarOpen" side="right">{{ tab.label }}</TooltipContent>
                        </Tooltip>

                        <!-- Section ⋮ : Frequency + Share. Expanded rail only. -->
                        <DropdownMenuRoot
                            v-if="hasKebab(tab)"
                            @update:open="(v) => (openMenuRow = v ? tab.label : (openMenuRow === tab.label ? '' : openMenuRow))"
                        >
                            <DropdownMenuTrigger as-child>
                                <button
                                    v-show="showKebab(tab)"
                                    type="button"
                                    class="nav-kebab"
                                    :aria-label="`${tab.label} options`"
                                    @click.stop.prevent
                                ><MoreHorizontal class="h-4 w-4" /></button>
                            </DropdownMenuTrigger>
                            <DropdownMenuPortal>
                                <DropdownMenuContent align="end" side="right" :side-offset="6" class="z-[60] min-w-[160px] rounded-[10px] border border-black/10 bg-white p-[5px] shadow-[0_10px_30px_rgba(0,0,0,0.14)] outline-none">
                                    <DropdownMenuItem
                                        v-if="hasFrequency(tab)"
                                        class="flex w-full cursor-pointer select-none items-center gap-2 rounded-[7px] px-2.5 py-[7px] text-[13.5px] text-[#3a3a3a] outline-none data-[highlighted]:bg-black/[0.06]"
                                        @select="openFrequency(tab)"
                                    ><Clock class="h-4 w-4" /> Frequency</DropdownMenuItem>
                                    <DropdownMenuItem
                                        class="flex w-full cursor-pointer select-none items-center gap-2 rounded-[7px] px-2.5 py-[7px] text-[13.5px] text-[#3a3a3a] outline-none data-[highlighted]:bg-black/[0.06]"
                                        @select="openShare(tab)"
                                    ><Share class="h-4 w-4" /> Share</DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenuPortal>
                        </DropdownMenuRoot>
                        <!-- New chat - a separate action on the right edge of the Chat row
                             (expanded rail only; collapsed keeps the single icon target). -->
                        <Link
                            v-if="tab.newChatHref && sidebarOpen"
                            :href="tab.newChatHref"
                            title="New chat" aria-label="New chat"
                            class="absolute right-1.5 top-1/2 -translate-y-1/2 p-1.5 rounded-[8px] transition-colors"
                            :class="tab.active ? 'text-white/80 hover:text-white hover:bg-white/20' : 'text-white/50 hover:text-white hover:bg-white/10'"
                        >
                            <SquarePen class="h-4 w-4" />
                        </Link>
                    </div>
                </template>
            </nav>

            <!-- Footer: Talk to us → Affiliate → Credits meter + Upgrade → account menu.
                 Pinned to the bottom; rows collapse to icon + tiny label in the rail. -->
            <div class="shrink-0 py-3 space-y-1" :class="sidebarOpen ? 'px-3' : 'px-2'">
                <!-- New users see the onboarding checklist here; once it's done or
                     dismissed the original Talk to us / Earn rewards / Upgrade
                     trio takes its place. -->
                <SidebarGetStarted
                    v-if="todoActive"
                    :todo="todo"
                    :sidebar-open="sidebarOpen"
                    :employee-id="currentAgentId"
                    :creators-count="badgeFor('sourced-creator')"
                    @expand="sidebarOpen = true"
                />
                <template v-else>
                <Tooltip :disabled="sidebarOpen">
                <TooltipTrigger as-child>
                <a
                    :href="bookCallUrl" target="_blank" rel="noopener"
                    class="w-full flex h-10 rounded-[10px] text-[12px] font-semibold uppercase tracking-[0.08em] hover:bg-white/10 transition-colors"
                    :class="sidebarOpen ? 'items-center gap-3 px-3' : 'items-center justify-center px-1'"
                    style="color:#ec4899;"
                >
                    <PhoneCall class="h-4 w-4 shrink-0" />
                    <span v-if="sidebarOpen" class="whitespace-nowrap">Talk to us</span>
                </a>
                </TooltipTrigger>
                <TooltipContent v-if="!sidebarOpen" side="right">Talk to us</TooltipContent>
                </Tooltip>

                <Tooltip :disabled="sidebarOpen">
                <TooltipTrigger as-child>
                <a
                    :href="affiliateUrl" target="_blank" rel="noopener"
                    class="w-full flex h-10 rounded-[10px] text-[12px] font-semibold uppercase tracking-[0.08em] text-white/60 hover:bg-white/10 hover:text-white transition-colors"
                    :class="sidebarOpen ? 'items-center gap-3 px-3' : 'items-center justify-center px-1'"
                >
                    <Gift class="h-4 w-4 shrink-0" />
                    <span v-if="sidebarOpen" class="whitespace-nowrap">Earn rewards</span>
                </a>
                </TooltipTrigger>
                <TooltipContent v-if="!sidebarOpen" side="right">Earn rewards</TooltipContent>
                </Tooltip>

                <!-- Upgrade CTA + credits meter, merged into one gradient card →
                     Billing. The animated gradient is the upgrade affordance; the
                     bar + "N left" show remaining credits inline (a circular
                     loader stands in while the balance is still loading). -->
                <Tooltip :disabled="sidebarOpen">
                <TooltipTrigger as-child>
                <Link
                    :href="route('billing.index')"
                    class="upgrade-btn block w-full rounded-[10px] text-white overflow-hidden"
                    :class="{ 'upgrade-btn--animated': upgradeAnimated }"
                >
                    <template v-if="sidebarOpen">
                        <span class="flex items-center justify-between gap-2 px-3.5 pt-2.5 whitespace-nowrap">
                            <span class="flex items-center gap-2 text-[12px] font-bold uppercase tracking-[0.08em] whitespace-nowrap">
                                <Zap class="h-4 w-4 shrink-0" />
                                Upgrade
                            </span>
                            <Loader2 v-if="creditsLeft === null" class="h-3.5 w-3.5 animate-spin text-white/90 shrink-0" />
                            <span v-else class="text-[11px] font-semibold tabular-nums text-white/90 whitespace-nowrap shrink-0">{{ creditsLeft.toLocaleString() }} left</span>
                        </span>
                        <span class="block px-3.5 pb-2.5 pt-2">
                            <span class="block h-1.5 w-full rounded-full overflow-hidden" style="background:rgba(0,0,0,0.24);">
                                <span
                                    v-if="creditsLeft !== null"
                                    class="block h-full rounded-full transition-[width] duration-500"
                                    :style="{ width: (creditsFrac * 100) + '%', background: 'rgba(255,255,255,0.92)' }"
                                />
                            </span>
                        </span>
                    </template>
                    <span v-else class="flex flex-col items-center gap-1 py-2.5 px-1">
                        <Zap class="h-4 w-4 shrink-0" />
                        <Loader2 v-if="creditsLeft === null" class="h-3 w-3 animate-spin text-white/90" />
                        <span v-else class="block h-1.5 w-10 rounded-full overflow-hidden" style="background:rgba(0,0,0,0.24);">
                            <span
                                class="block h-full rounded-full"
                                :style="{ width: (creditsFrac * 100) + '%', background: 'rgba(255,255,255,0.92)' }"
                            />
                        </span>
                    </span>
                </Link>
                </TooltipTrigger>
                <TooltipContent v-if="!sidebarOpen" side="right">Upgrade</TooltipContent>
                </Tooltip>
                </template>

                <!-- Account + agent menu. Reachable in both states: a full row
                     when expanded, a compact avatar chip with a right-flyout
                     popover when collapsed. -->
                <div class="pt-3 mt-1" style="border-top:1px solid rgba(255,255,255,0.14);">
                    <AgentPicker :collapsed="!sidebarOpen" />
                </div>
            </div>
        </aside>

        <!-- Backdrop - mobile only: dims content behind the expanded sidebar. -->
        <div v-if="sidebarOpen" @click="sidebarOpen = false" class="lg:hidden fixed inset-0 z-40 bg-black/50" />

        <!-- Content - always clears the icon rail (76px); on desktop it's pushed
             further right while the sidebar is expanded (the mobile expand overlays). -->
        <main
            class="flex-1 min-w-0 overflow-x-hidden transition-[margin]"
            :class="sidebarOpen ? 'ml-[76px] lg:ml-[270px]' : 'ml-[76px]'"
        >
            <!-- Impersonation banner - persistent while an admin views another user -->
            <div
                v-if="impersonating"
                class="sticky top-0 z-30 flex items-center justify-between gap-3 px-4 sm:px-6 py-2.5 text-white text-[13px]"
                style="background:#ec4899; border-bottom:1px solid #000;"
            >
                <span class="flex items-center gap-2 min-w-0">
                    <Shield class="h-4 w-4 shrink-0" />
                    <span class="truncate">
                        Viewing as <strong>{{ impersonating.target.email }}</strong>
                        <span class="opacity-80 hidden sm:inline"> - impersonated by {{ impersonating.admin.email }}</span>
                    </span>
                </span>
                <button
                    type="button"
                    @click="leaveImpersonation"
                    :disabled="leavingImpersonation"
                    class="shrink-0 px-3 py-1 text-[12px] font-semibold uppercase tracking-[0.08em] font-['JetBrains_Mono'] bg-black text-white hover:bg-white hover:text-black transition-colors"
                    style="border:1px solid #000;"
                >
                    {{ leavingImpersonation ? 'Leaving…' : 'Leave impersonation' }}
                </button>
            </div>
            <IntegrationErrorBanner class="m-6 mb-0" />
            <slot />
        </main>

        <!-- Card-action floating card (ENG-546): a primary-color confirmation
             pinned to the very top-right of the whole app (teleported to body so
             nothing can stack over it). The entire card is a link into the exact
             chat thread the dispatch spun up; only the close cross doesn't
             navigate. Auto-closes after 8s. -->
        <Teleport to="body">
            <Transition name="page">
                <component
                    :is="taskChatHref ? Link : 'div'"
                    v-if="popupOpen"
                    :href="taskChatHref || undefined"
                    @click="closePopup"
                    class="fixed z-[100] right-4 top-4 block w-80 rounded-xl p-4 pr-10 text-white"
                    :class="taskChatHref ? 'cursor-pointer' : ''"
                    style="background:#ec4899; box-shadow:0 12px 40px rgba(236,72,153,0.38);"
                >
                    <button
                        type="button"
                        aria-label="Dismiss"
                        @click.stop.prevent="closePopup"
                        class="absolute right-2 top-2 text-white/80 hover:text-white"
                    ><X class="h-6 w-6" /></button>
                    <p class="text-[13px] font-bold leading-snug">{{ dispatch.lastLabel || 'Task' }} started in the background.</p>
                    <p v-if="taskChatHref" class="mt-2 text-[13px] font-bold leading-snug underline underline-offset-2 decoration-white/50">View task in chat</p>
                </component>
            </Transition>
        </Teleport>

        <!-- The two things a sidebar row's ⋮ opens, plus the manage-links list they
             both reach. Mounted on the shell rather than the page, because the
             kebab is on the shell — a Share modal that only existed on Work Review
             would be missing exactly where the rail is (Chat, Billing, Settings). -->
        <template v-if="currentAgent">
            <ShareModal
                :show="!!shareFor"
                :employee="currentAgent"
                :section="shareFor?.section ?? 'research'"
                :section-label="shareFor?.label ?? ''"
                @manage="shareFrom = shareFor; shareFor = null; linksOpen = true"
                @close="shareFor = null"
            />
            <ShareLinksModal
                :show="linksOpen"
                :employee="currentAgent"
                :can-go-back="!!shareFrom"
                @back="shareFor = shareFrom; shareFrom = null; linksOpen = false"
                @close="linksOpen = false; shareFrom = null"
            />

            <!-- ONE schedule modal for every row: Research renders its tabs, the
                 other rows render the same list with the tab bar omitted. Two
                 different-looking editors for the same job read as two features. -->
            <ScheduleModal
                :show="!!freqFor"
                :employee="currentAgent"
                :jobs="frequencyJobs ?? {}"
                :section="freqFor?.section ?? 'research'"
                :section-label="freqFor?.label ?? ''"
                @saved="onScheduleSaved"
                @close="freqFor = null"
            />
        </template>

        <FlashMessages />
        <Toaster />
        <AssetModal />
    </div>
    </TooltipProvider>
</template>

<style scoped>
/* Section ⋮ on the dark rail. Sits where the count pill sits (the count yields
   while this is showing), so the two never collide. */
.nav-kebab {
    position: absolute; right: 6px; top: 50%; transform: translateY(-50%);
    display: inline-flex; align-items: center; justify-content: center;
    width: 26px; height: 26px; border-radius: 7px;
    color: rgba(255, 255, 255, 0.6); background: transparent; border: 0;
    cursor: pointer; transition: background .12s, color .12s;
}
.nav-kebab:hover { background: rgba(255, 255, 255, 0.16); color: #fff; }
/* Clearance for the ⋮ so the count sits beside it instead of under it. */
.nav-count--shifted { margin-right: 26px; }

/* Upgrade CTA: a colorful gradient. Static by default; the slow drift (the
   `--animated` modifier) is reserved for when we want to draw the eye — a
   non-subscribed user, or a subscriber running low on credits. */
.upgrade-btn {
    background: linear-gradient(115deg, #ec4899, #8b5cf6, #f59e0b, #ec4899);
    background-size: 300% 300%;
    box-shadow: 0 4px 14px rgba(236, 72, 153, 0.28);
    transition: filter 0.15s ease;
}
.upgrade-btn:hover { filter: brightness(1.1); }
.upgrade-btn--animated {
    animation: upgrade-drift 9s ease-in-out infinite;
}
@keyframes upgrade-drift {
    0%   { background-position: 0% 50%; }
    50%  { background-position: 100% 50%; }
    100% { background-position: 0% 50%; }
}
@media (prefers-reduced-motion: reduce) {
    .upgrade-btn--animated { animation: none; }
}
</style>
