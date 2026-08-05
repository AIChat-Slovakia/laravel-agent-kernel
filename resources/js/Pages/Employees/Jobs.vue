<!--
  Scheduled jobs - an agent's cron section in the agent-first sidebar.
  Lists every job (enabled first) with a plain-English schedule and next run.
  Edit / pause / resume / reset all run over SSH to the agent's VM, which is slow
  (5–20s), so the server applies them on a queue: the request returns immediately,
  the job shows a "pending" state with its controls locked, and this page polls
  until the change resolves (or surfaces an error). Controls are also disabled
  when the agent is offline. Schedule helpers carried over from the old Overview page.
-->
<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import SettingsTabs from '@/Components/SettingsTabs.vue';
import { Head, router } from '@inertiajs/vue3';
import { CalendarClock, Pencil, Pause, Play, RotateCcw } from 'lucide-vue-next';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import JobScheduleEditor from './Partials/JobScheduleEditor.vue';

const props = defineProps({
    employee: { type: Object, required: true },
    cronJobs: { type: Array, default: () => [] },
});

const PENDING_LABELS = { edit: 'Updating…', enable: 'Resuming…', disable: 'Pausing…', reset: 'Restoring…' };

const online = computed(() => props.employee.is_online === true);
const actionError = ref('');
const submitting = ref(false);
const editing = ref(null);

const anyPending = computed(() => props.cronJobs.some((j) => j.pending_action));

// Automations are shown grouped by theme so the ~12 predefined jobs read as a
// short, digestible list rather than a dense wall of cards. Group + friendly
// title/description come from the server (AutomationPresenter); order is fixed
// and empty groups (e.g. no agent-created jobs) are dropped.
const GROUPS = [
    { key: 'research', label: 'Research' },
    { key: 'creative', label: 'Creative' },
    { key: 'reporting', label: 'Reporting' },
    { key: 'other', label: 'Other' },
];
const groupedJobs = computed(() =>
    GROUPS
        .map((g) => ({ ...g, jobs: props.cronJobs.filter((j) => (j.group || 'other') === g.key) }))
        .filter((g) => g.jobs.length > 0),
);

// The groups are surfaced as tabs at the top rather than stacked, so only one
// category is shown at a time. Falls back to the first available group when the
// selected one becomes empty (e.g. after a poll refresh).
const activeGroupKey = ref(null);
const activeGroup = computed(() => {
    const groups = groupedJobs.value;
    if (!groups.length) return null;
    return groups.find((g) => g.key === activeGroupKey.value) ?? groups[0];
});

// While any job is mid-change, re-fetch only the cronJobs prop on an interval so the
// pending state and result land without a full navigation. Stop once nothing is pending.
let pollTimer = null;
function startPolling() {
    if (pollTimer) return;
    pollTimer = setInterval(() => {
        router.reload({
            only: ['cronJobs'],
            preserveScroll: true,
            onSuccess: () => { if (!anyPending.value) stopPolling(); },
        });
    }, 2500);
}
function stopPolling() {
    if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
}
onMounted(() => { if (anyPending.value) startPolling(); });
onUnmounted(stopPolling);

function locked(job) {
    return !online.value || !!job.pending_action || submitting.value;
}

function postAction(routeName, job, confirmMsg) {
    if (locked(job)) return;
    if (confirmMsg && !window.confirm(confirmMsg)) return;
    actionError.value = '';
    submitting.value = true;
    router.post(
        route(routeName, { employee: props.employee.id, job: job.id }),
        {},
        {
            preserveScroll: true,
            onError: (errors) => { actionError.value = errors.job || 'Action failed. Please try again.'; },
            onSuccess: () => startPolling(),
            onFinish: () => { submitting.value = false; },
        },
    );
}

function toggle(job) {
    postAction(job.enabled ? 'employees.jobs.disable' : 'employees.jobs.enable', job);
}

function resetJob(job) {
    postAction('employees.jobs.reset', job, 'Reset this job to its default schedule? Your changes will be discarded.');
}

function openEditor(job) {
    if (locked(job)) return;
    actionError.value = '';
    editing.value = job;
}

// Render a cron job's schedule in plain English. Falls back to the raw
// expression for shapes we don't recognize.
function describeSchedule(job) {
    const tzSuffix = job.schedule_tz ? ` (${job.schedule_tz})` : '';
    if (job.schedule_kind === 'every') return `Every ${humanInterval(job.schedule_expr)}`;
    if (job.schedule_kind === 'at') return `Once on ${humanDateTime(job.schedule_expr || job.next_run_at)}`;
    if (job.schedule_kind === 'cron') return humanCron(job.schedule_expr) + tzSuffix;
    return job.schedule_expr || 'Scheduled';
}

function humanInterval(s) {
    if (!s) return '';
    const m = String(s).match(/^(\d+)([smhd])$/);
    if (!m) return s;
    const n = parseInt(m[1], 10);
    // Whole weeks read as weeks ("Every 2 weeks", the simple biweekly preset).
    if (m[2] === 'd' && n % 7 === 0) return n === 7 ? 'week' : `${n / 7} weeks`;
    const unit = { s: 'second', m: 'minute', h: 'hour', d: 'day' }[m[2]];
    return n === 1 ? unit : `${n} ${unit}s`;
}

function humanDateTime(iso) {
    if (!iso) return 'a scheduled time';
    try {
        return new Date(iso).toLocaleString(undefined, {
            weekday: 'short', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit',
        });
    } catch { return iso; }
}

function humanCron(expr) {
    if (!expr) return 'On a schedule';
    const parts = expr.trim().split(/\s+/);
    if (parts.length !== 5) return `Cron: ${expr}`;
    const [min, hour, dom, mon, dow] = parts;
    const days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    const minNum = /^\d+$/.test(min) ? parseInt(min, 10) : null;
    const hourNum = /^\d+$/.test(hour) ? parseInt(hour, 10) : null;
    const time = (minNum !== null && hourNum !== null)
        ? `${String(hourNum).padStart(2, '0')}:${String(minNum).padStart(2, '0')}` : null;
    const everyN = /^\*\/(\d+)$/.exec(min);
    if (everyN && hour === '*' && dom === '*' && mon === '*' && dow === '*') return `Every ${everyN[1]} minutes`;
    if (min === '0' && hour === '*' && dom === '*' && mon === '*' && dow === '*') return 'Every hour';
    if (!time) return `Cron: ${expr}`;
    if (dom === '*' && mon === '*' && dow === '*') return `Every day at ${time}`;
    if (dom === '*' && mon === '*' && dow === '1-5') return `Every weekday at ${time}`;
    if (dom === '*' && mon === '*' && dow === '0,6') return `Every weekend at ${time}`;
    if (dom === '*' && mon === '*' && /^\d$/.test(dow)) return `Every ${days[parseInt(dow, 10)]} at ${time}`;
    if (dom === '*' && mon === '*' && /^[\d,]+$/.test(dow)) {
        const names = dow.split(',').map(d => days[parseInt(d, 10)]).filter(Boolean);
        return `Every ${names.join(', ')} at ${time}`;
    }
    return `At ${time} (cron ${expr})`;
}
</script>

<template>
    <Head :title="`${employee.name} - Automations`" />

    <AuthenticatedLayout>
        <div class="p-6 sm:p-8">
            <header class="pb-5" style="border-bottom:1px solid #e5e7eb;">
                <h1 class="dash-h1">Settings</h1>
                <p class="dash-sub mt-2 max-w-2xl">Manage your account, billing, and usage.</p>
            </header>
            <div class="mt-6">
                <SettingsTabs active="automations" :usage-employee-id="employee.id" />
            </div>
            <p class="dash-sub max-w-2xl">The recurring work this agent does for you, grouped by what it's for.</p>

            <p v-if="actionError" class="mt-4 p-3 text-[13px] font-bold" style="border:1px solid #000; background:#fef2f2; color:#dc2626;">{{ actionError }}</p>
            <p v-if="!online" class="mt-4 p-3 text-[13px]" style="border:1px solid #000; background:#f6f6f6;">
                This agent is offline. Start it to edit, pause, or resume its automations.
            </p>

            <div v-if="cronJobs.length === 0" class="dash-card mt-8 text-center py-16 px-6">
                <CalendarClock class="h-8 w-8 text-[#ccc] mx-auto mb-3" />
                <p class="dash-sub">No automations yet. Ask your agent in chat to set one up.</p>
            </div>

            <div v-else class="mt-8">
                <!-- Category tabs - one group at a time instead of a long stack. -->
                <div class="flex flex-wrap gap-1 border-b mb-6" style="border-color:#e5e7eb;">
                    <button
                        v-for="group in groupedJobs"
                        :key="group.key"
                        type="button"
                        class="inline-flex items-center gap-2 px-4 py-2.5 text-[13px] font-semibold transition-colors -mb-px border-b-2"
                        :style="activeGroup && activeGroup.key === group.key
                            ? { color: '#ec4899', borderColor: '#ec4899' }
                            : { color: '#6b7280', borderColor: 'transparent' }"
                        @click="activeGroupKey = group.key"
                    >
                        {{ group.label }}
                        <span class="dash-pill">{{ group.jobs.length }}</span>
                    </button>
                </div>

                <div v-if="activeGroup" class="space-y-3">
                        <div
                            v-for="job in activeGroup.jobs"
                            :key="job.id"
                            class="dash-card p-5"
                        >
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="font-bold text-[15px] truncate">{{ job.title || job.name }}</span>
                                <span v-if="job.pending_action" class="dash-pill animate-pulse">{{ PENDING_LABELS[job.pending_action] || 'Working…' }}</span>
                                <span v-else-if="job.enabled" class="dash-pill"><span class="dash-dot" style="background:#16a34a;" />Active</span>
                                <span v-else class="dash-pill">Paused</span>
                            </div>

                            <!-- Predefined automations carry plain-language copy (cadence included);
                                 agent-created ones have none, so we fall back to the schedule. -->
                            <p v-if="job.description" class="mt-1.5 text-[13px] text-[#555] leading-relaxed max-w-2xl">{{ job.description }}</p>
                            <div v-else class="mt-1.5 flex items-center gap-2 text-[12px] text-[#555]">
                                <CalendarClock class="h-4 w-4 text-[#999] shrink-0" />
                                <span class="truncate">{{ describeSchedule(job) }}</span>
                            </div>

                            <p v-if="job.sync_error && !job.pending_action" class="mt-3 p-2 text-[12px]" style="border:1px solid #000; background:#fef2f2; color:#dc2626;">{{ job.sync_error }}</p>

                            <div class="mt-4 flex flex-wrap items-center gap-2" style="border-top:1px solid #eee; padding-top:14px;">
                                <button
                                    type="button"
                                    class="dash-btn dash-btn--ghost dash-btn--sm inline-flex items-center gap-1.5"
                                    :disabled="locked(job)"
                                    @click="toggle(job)"
                                >
                                    <component :is="job.enabled ? Pause : Play" class="h-3.5 w-3.5" />
                                    {{ job.enabled ? 'Pause' : 'Resume' }}
                                </button>
                                <button
                                    type="button"
                                    class="dash-btn dash-btn--ghost dash-btn--sm inline-flex items-center gap-1.5"
                                    :disabled="locked(job)"
                                    @click="openEditor(job)"
                                >
                                    <Pencil class="h-3.5 w-3.5" /> Edit
                                </button>
                                <button
                                    v-if="job.is_customized"
                                    type="button"
                                    class="dash-btn dash-btn--ghost dash-btn--sm inline-flex items-center gap-1.5 ml-auto text-[#999]"
                                    :disabled="locked(job)"
                                    @click="resetJob(job)"
                                >
                                    <RotateCcw class="h-3.5 w-3.5" /> Reset to default
                                </button>
                            </div>
                        </div>
                </div>
            </div>
        </div>

        <JobScheduleEditor
            :show="editing !== null"
            :employee="employee"
            :job="editing"
            @saved="startPolling"
            @close="editing = null"
        />
    </AuthenticatedLayout>
</template>
