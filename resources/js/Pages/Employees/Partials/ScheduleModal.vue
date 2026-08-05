<!--
  How often Selzee produces something — the Frequency behind every sidebar row's ⋮.

  ONE modal for all of them, deliberately. Research owns several automations and
  gets tabs; the other rows own one and get the same modal with the tab bar
  omitted. Two different-looking schedule editors for the same job (which is what
  the old `JobScheduleEditor variant="simple"` gave the Kind pages) reads as two
  different features.

  Research's four FIXED tabs, not one per job: the tab bar has to read the same
  whether a user tracks one competitor or nine, so the variable-length thing
  (competitors) is a list INSIDE a tab rather than the tab axis itself.

  The tabs also resolve a naming collision. Research already had two different
  things both called "own brand": the `customer` research category is labelled
  "Own brand" in the sidebar tree while its cron is `customer-intel` ("Customer
  insights"), and separately the own-brand SCAN rides the competitor scan-cron
  family and renders as a row under Competitor Scan. So:

    Competitors  → competitor:<slug>   one row per tracked brand
    Own brand    → own-brand           the own-brand scan (ENG-752)
    Trends       → trend               trend-research
    Audience     → customer            customer-intel

  "Audience" is the disambiguation. The own-brand scan's tab here is also the
  surface `FrequencyJobMap` was waiting for before it would expose that job at
  all — it used to be dropped for want of somewhere to put it.

  Each row saves on change rather than behind one Save button: with N rows, a
  single Save would either batch N requests or silently discard the edits you
  did not get to.
-->
<script setup>
import Modal from '@/Components/Modal.vue';
import { Link, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { Check, Loader2, SlidersHorizontal } from 'lucide-vue-next';

const props = defineProps({
    show: { type: Boolean, default: false },
    employee: { type: Object, required: true },
    // The shared `frequency_jobs` map: { <key>: { id, title, enabled, preset } }.
    jobs: { type: Object, default: () => ({}) },
    // Which sidebar row opened this: 'research' (tabbed) or a single-job row.
    section: { type: String, default: 'research' },
    sectionLabel: { type: String, default: '' },
});
const emit = defineEmits(['close', 'saved']);

const PRESETS = [
    { value: 'daily', label: 'Daily' },
    { value: 'twice_weekly', label: 'Twice a week' },
    { value: 'weekly', label: 'Weekly' },
    { value: 'biweekly', label: 'Every 2 weeks' },
];

const TABS = [
    { key: 'competitors', label: 'Competitors', blurb: 'How often Selzee re-scans each brand you track.' },
    { key: 'own-brand', label: 'Own brand', blurb: 'How often Selzee scans your own ads, posts and mentions.' },
    { key: 'trend', label: 'Trends', blurb: 'How often Selzee looks for new formats and topics in your niche.' },
    { key: 'customer', label: 'Audience', blurb: 'How often Selzee refreshes what it knows about your customers.' },
];

// The single-job rows. The key is the `frequency_jobs` key; the blurb is the same
// sentence shape the Research tabs use, so the modal reads alike everywhere.
// Content's blurb names its own limit: the row shows ads AND social posts, but only
// ads are produced on a schedule, so this control governs half of what the row
// holds. Saying so is the point - the alternative is a Frequency that silently
// leaves posts out and looks like it covers them.
const SINGLE = {
    concept: { key: 'concepts', blurb: 'How often Selzee turns fresh research into new ad concepts.' },
    content: { key: 'ads', blurb: 'How often Selzee turns concepts and winners into ready-to-test ads. Social posts are written on request, not on a schedule.' },
    'sourced-creator': { key: 'creators', blurb: 'How often Selzee sources and vets new UGC creators.' },
};

const tabbed = computed(() => props.section === 'research');
const single = computed(() => SINGLE[props.section] ?? null);

const tab = ref('competitors');

// The sidebar's agent list carries no brand_name, so this is usually blank — the
// own-brand row then falls back to the job's own title ("Own brand scan"), which
// says more than a generic "Your brand" would.
const brandName = computed(() => props.employee?.brand_name || '');

// A per-competitor scan's title arrives as "Competitor scan: Colgate"; the row
// only needs the brand.
function rowLabel(key, job) {
    const title = String(job?.title || '').trim();
    const m = title.match(/^Competitor scan:\s*(.+)$/i);
    if (m) return m[1].trim();
    if (key === 'own-brand' && brandName.value) return brandName.value;
    return title || key;
}

// The rows on show. Off Research it is the one job the row owns; on Research it is
// the active tab's — Competitors being the only many-row tab, the other three a
// single job each rendered with the same row so the tabs read alike.
const rows = computed(() => {
    const jobs = props.jobs ?? {};

    if (!tabbed.value) {
        const key = single.value?.key;
        const job = key ? jobs[key] : null;
        return job ? [{ key, label: rowLabel(key, job), job }] : [];
    }

    if (tab.value === 'competitors') {
        return Object.keys(jobs)
            .filter((k) => k.startsWith('competitor:'))
            .map((k) => ({ key: k, label: rowLabel(k, jobs[k]), job: jobs[k] }))
            .sort((a, b) => a.label.localeCompare(b.label));
    }
    const job = jobs[tab.value];
    return job ? [{ key: tab.value, label: rowLabel(tab.value, job), job }] : [];
});

const activeTab = computed(() => TABS.find((t) => t.key === tab.value) ?? TABS[0]);

const heading = computed(() => (tabbed.value
    ? 'Research schedule'
    : `${props.sectionLabel || 'Output'} schedule`));
const blurb = computed(() => (tabbed.value ? activeTab.value.blurb : (single.value?.blurb ?? '')));

// Which tabs have anything to show. A tab with no automation is disabled rather
// than hidden, so the bar does not reshuffle between agents.
function tabHasJobs(key) {
    const jobs = props.jobs ?? {};
    if (key === 'competitors') return Object.keys(jobs).some((k) => k.startsWith('competitor:'));
    return !!jobs[key];
}

// Land on a tab that actually has rows, so the modal never opens on "nothing here".
watch(() => props.show, (open) => {
    if (!open) return;
    error.value = '';
    saved.value = {};
    if (tabbed.value) tab.value = (TABS.find((t) => tabHasJobs(t.key)) ?? TABS[0]).key;
});

// ── Saving ──────────────────────────────────────────────────────────────────
const busy = ref({});     // row key → in flight
const saved = ref({});    // row key → recently persisted (a tick, then it fades)
const error = ref('');

function setPreset(row, value) {
    if (!row.job || value === row.job.preset || busy.value[row.key]) return;
    busy.value = { ...busy.value, [row.key]: true };
    error.value = '';
    router.patch(
        route('employees.jobs.update', { employee: props.employee.id, job: row.job.id }),
        { simple: true, frequency: value },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                saved.value = { ...saved.value, [row.key]: true };
                // Re-read the shared prop so the row reflects what the server
                // actually stored, rather than what we asked for.
                emit('saved');
            },
            onError: (errors) => {
                error.value = errors.frequency || Object.values(errors)[0] || 'Could not update the frequency.';
            },
            onFinish: () => {
                const next = { ...busy.value };
                delete next[row.key];
                busy.value = next;
            },
        },
    );
}

function toggleActive(row) {
    if (!row.job || busy.value[row.key]) return;
    busy.value = { ...busy.value, [row.key]: true };
    error.value = '';
    const name = row.job.enabled ? 'employees.jobs.disable' : 'employees.jobs.enable';
    router.post(
        route(name, { employee: props.employee.id, job: row.job.id }),
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => emit('saved'),
            onError: (errors) => {
                error.value = Object.values(errors)[0] || 'Could not change that.';
            },
            onFinish: () => {
                const next = { ...busy.value };
                delete next[row.key];
                busy.value = next;
            },
        },
    );
}
</script>

<template>
    <Modal :show="show" max-width="2xl" @close="emit('close')">
        <div class="relative p-6">
            <!-- Where the close cross used to be. This modal covers ONE row's
                 schedule; Automations is the full list, including the reporting and
                 inspiration jobs no sidebar row owns. Done (and the backdrop) still
                 closes, so nothing is lost by giving the corner to the way out. -->
            <!-- `close` fires before the visit: this modal lives on the layout, not
                 the page, so it survives an Inertia navigation and would otherwise
                 sit open on top of the Automations page it just sent you to. -->
            <Link
                :href="route('employees.jobs', { employee: employee.id })"
                class="absolute right-4 top-4 inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 text-[12.5px] font-semibold text-gray-500 transition hover:bg-black/[0.05] hover:text-[#17181c]"
                @click="emit('close')"
            >
                <SlidersHorizontal class="h-3.5 w-3.5 shrink-0" />
                <span class="hidden sm:inline">Manage all automations</span>
                <span class="sm:hidden">All automations</span>
            </Link>

            <h2 class="dash-h2 pr-[130px] sm:pr-[210px]">{{ heading }}</h2>
            <p class="dash-sub mt-1">{{ blurb }}</p>

            <!-- Research only. Four fixed tabs: the bar reads the same whether one
                 brand is tracked or nine. A single-job row shows no tab bar — one
                 tab is not a choice. -->
            <div v-if="tabbed" class="mt-5 flex flex-wrap gap-1 border-b border-gray-100 pb-px">
                <button
                    v-for="t in TABS"
                    :key="t.key"
                    type="button"
                    class="rs-tab"
                    :class="{ 'rs-tab--on': tab === t.key, 'rs-tab--off': !tabHasJobs(t.key) }"
                    :disabled="!tabHasJobs(t.key)"
                    @click="tab = t.key"
                >{{ t.label }}</button>
            </div>

            <div class="mt-4 max-h-[46vh] overflow-y-auto pr-1">
                <p v-if="!rows.length" class="py-6 text-center text-[13.5px] text-gray-500">
                    Selzee has nothing scheduled here yet.
                </p>

                <div v-for="row in rows" :key="row.key" class="rs-row">
                    <span class="min-w-0 flex-1 truncate text-[14.5px] font-semibold text-[#17181c]">{{ row.label }}</span>

                    <div class="flex shrink-0 items-center gap-2">
                        <Loader2 v-if="busy[row.key]" class="h-3.5 w-3.5 animate-spin text-gray-400" />
                        <Check v-else-if="saved[row.key]" class="h-3.5 w-3.5" style="color:#16a34a;" />

                        <select
                            class="dash-input rs-select"
                            :value="row.job.preset ?? ''"
                            :disabled="busy[row.key]"
                            @change="setPreset(row, $event.target.value)"
                        >
                            <!-- An agent-authored cron the preset list cannot
                                 represent shows as Custom rather than snapping to a
                                 preset the job does not actually run on. -->
                            <option v-if="!row.job.preset" value="" disabled>Custom</option>
                            <option v-for="p in PRESETS" :key="p.value" :value="p.value">{{ p.label }}</option>
                        </select>

                        <button
                            type="button"
                            class="rs-toggle"
                            :class="row.job.enabled ? 'rs-toggle--on' : ''"
                            :disabled="busy[row.key]"
                            :aria-label="row.job.enabled ? 'Pause' : 'Unpause'"
                            :title="row.job.enabled ? 'Running — click to pause' : 'Paused — click to resume'"
                            @click="toggleActive(row)"
                        ><span class="rs-toggle__dot" /></button>
                    </div>
                </div>
            </div>

            <p v-if="error" class="mt-3 text-[13px] font-bold" style="color:#dc2626;">{{ error }}</p>

            <div class="mt-5 flex justify-end border-t border-gray-100 pt-4">
                <button type="button" class="dash-btn dash-btn--solid dash-btn--sm" @click="emit('close')">Done</button>
            </div>
        </div>
    </Modal>
</template>

<style scoped>
.rs-tab {
    padding: 7px 12px; border: 0; background: none; cursor: pointer;
    font-size: 13.5px; font-weight: 600; color: #6b7280;
    border-bottom: 2px solid transparent; transition: color .12s, border-color .12s;
}
.rs-tab:hover:not(:disabled) { color: #17181c; }
.rs-tab--on { color: #17181c; border-bottom-color: #ec4899; }
.rs-tab--off { opacity: .4; cursor: default; }

.rs-row {
    display: flex; align-items: center; gap: 12px;
    padding: 11px 2px; border-bottom: 1px solid rgba(0, 0, 0, 0.05);
}
.rs-row:last-child { border-bottom: 0; }
.rs-select { height: 34px; padding: 0 8px; font-size: 13.5px; width: 148px; }

/* Running / paused, as one control rather than a Pause button that changes label. */
.rs-toggle {
    position: relative; width: 38px; height: 22px; border-radius: 999px;
    background: #d1d5db; border: 0; cursor: pointer; transition: background .14s;
}
.rs-toggle--on { background: #ec4899; }
.rs-toggle:disabled { opacity: .5; cursor: default; }
.rs-toggle__dot {
    position: absolute; top: 3px; left: 3px; width: 16px; height: 16px;
    border-radius: 999px; background: #fff; transition: transform .14s;
}
.rs-toggle--on .rs-toggle__dot { transform: translateX(16px); }
</style>
