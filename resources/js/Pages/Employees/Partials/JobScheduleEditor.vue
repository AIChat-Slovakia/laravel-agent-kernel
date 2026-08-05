<!--
  Friendly schedule builder for a scheduled job. Users pick a Frequency
  (Daily / Weekly / Hourly / Every N minutes / Once) and the matching fields;
  the server (CronTool::buildScheduleArgs) turns that into the gateway's
  cron/every/at flags. We never expose raw cron syntax.

  Schedules the builder can't represent (an agent-authored cron like */7 2 * * *)
  open read-only - the user is told to ask the agent in chat. Enable/disable/reset
  still work from the card for those.

  Two variants share this modal. `full` (the Automations page) is the builder
  above. `simple` (the Research/Concepts Frequency button) shows only four
  cadence presets + a pause/resume row: the server derives the concrete
  schedule (SimpleFrequencySchedule) and activates the job on save, so a
  non-technical user never thinks about times, days or timezones. The simple
  job prop is the lean `research_jobs` shape: { id, title, enabled, preset }.
-->
<script setup>
import Modal from '@/Components/Modal.vue';
import { router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { X } from 'lucide-vue-next';

const props = defineProps({
    show: { type: Boolean, default: false },
    employee: { type: Object, required: true },
    job: { type: Object, default: null },
    variant: { type: String, default: 'full' }, // 'full' | 'simple'
});

const emit = defineEmits(['close', 'saved']);

const simple = computed(() => props.variant === 'simple');

// The simple editor sets the cadence of ONE automation, so it names the task.
// A per-competitor scan reads "{Competitor} scan"; the other streams use their
// task title ("Customer insights", "Trend research", "Concept development").
const taskLabel = computed(() => {
    const t = String(props.job?.title || '').trim();
    const m = t.match(/^Competitor scan:\s*(.+)$/i);
    if (m) return `${m[1].trim()} scan`;
    return t;
});
const simpleTitle = computed(() => (taskLabel.value ? `Set frequency of ${taskLabel.value}` : 'Set frequency'));
const simpleSubtitle = computed(() => (taskLabel.value
    ? `Choose how often Selzee does ${taskLabel.value} and hands you final output.`
    : 'Choose how often this runs and hands you the final output.'));

const PRESETS = [
    { value: 'daily', label: 'Daily' },
    { value: 'twice_weekly', label: 'Twice a week' },
    { value: 'weekly', label: 'Weekly' },
    { value: 'biweekly', label: 'Every 2 weeks' },
];
const preset = ref(null);
const savedPreset = ref(null); // the job's cadence when the modal opened — Save gates on a change from this
const activeLocal = ref(true);
const toggling = ref(false);

// Mirror CronTool::MIN_EVERY_MINUTES - minutes-based jobs can't run tighter than this.
const MIN_EVERY_MINUTES = 30;
const DAY_LABELS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
const FREQUENCIES = [
    { value: 'daily', label: 'Daily' },
    { value: 'weekly', label: 'Weekly' },
    { value: 'hourly', label: 'Hourly' },
    { value: 'every_minutes', label: 'Every N minutes' },
    { value: 'once', label: 'Once' },
];

const form = ref(blankForm());
const unrepresentable = ref(false);
const processing = ref(false);
const error = ref('');

function browserTz() {
    try {
        return Intl.DateTimeFormat().resolvedOptions().timeZone || 'America/New_York';
    } catch {
        return 'America/New_York';
    }
}

function blankForm() {
    return {
        frequency: 'daily',
        time: '09:00',
        days: [1, 2, 3, 4, 5],
        interval: 1,
        at: '',
        tz: browserTz(),
    };
}

// Inverse of CronTool::buildScheduleArgs / Jobs.vue humanCron - map an existing
// job back into builder fields. Returns null when the shape can't be represented.
function parseScheduleToBuilder(job) {
    if (!job) return blankForm();
    const tz = job.schedule_tz || browserTz();

    if (job.schedule_kind === 'every') {
        const m = String(job.schedule_expr || '').match(/^(\d+)([smhd])$/);
        if (!m) return null;
        const n = parseInt(m[1], 10);
        if (m[2] === 'm') return { ...blankForm(), frequency: 'every_minutes', interval: n };
        if (m[2] === 'h') return { ...blankForm(), frequency: 'hourly', interval: n };
        return null; // seconds / days - not offered in the builder
    }

    if (job.schedule_kind === 'at') {
        return { ...blankForm(), frequency: 'once', at: toLocalInput(job.schedule_expr || job.next_run_at) };
    }

    if (job.schedule_kind === 'cron') {
        const parts = String(job.schedule_expr || '').trim().split(/\s+/);
        if (parts.length !== 5) return null;
        const [min, hour, dom, mon, dow] = parts;

        const everyN = /^\*\/(\d+)$/.exec(min);
        if (everyN && hour === '*' && dom === '*' && mon === '*' && dow === '*') {
            return { ...blankForm(), frequency: 'every_minutes', interval: parseInt(everyN[1], 10) };
        }
        if (min === '0' && hour === '*' && dom === '*' && mon === '*' && dow === '*') {
            return { ...blankForm(), frequency: 'hourly', interval: 1 };
        }
        if (!/^\d+$/.test(min) || !/^\d+$/.test(hour)) return null;
        const time = `${String(parseInt(hour, 10)).padStart(2, '0')}:${String(parseInt(min, 10)).padStart(2, '0')}`;
        if (dom !== '*' || mon !== '*') return null;
        if (dow === '*') return { ...blankForm(), frequency: 'daily', time, tz };
        const days = parseDows(dow);
        if (days === null) return null;
        return { ...blankForm(), frequency: 'weekly', time, days, tz };
    }

    return null;
}

// Parse a cron day-of-week field into [0..6]: comma lists (1,3,5), ranges (1-5),
// and single days. Returns null for anything fancier.
function parseDows(dow) {
    const out = new Set();
    for (const token of dow.split(',')) {
        const range = /^(\d)-(\d)$/.exec(token);
        if (range) {
            const a = parseInt(range[1], 10);
            const b = parseInt(range[2], 10);
            if (a > b || b > 6) return null;
            for (let i = a; i <= b; i++) out.add(i);
        } else if (/^\d$/.test(token)) {
            const n = parseInt(token, 10);
            if (n > 6) return null;
            out.add(n);
        } else {
            return null;
        }
    }
    return out.size ? [...out].sort((a, b) => a - b) : null;
}

function toLocalInput(iso) {
    if (!iso) return '';
    try {
        const d = new Date(iso);
        if (isNaN(d.getTime())) return '';
        // YYYY-MM-DDTHH:MM in local time, for <input type="datetime-local">.
        const pad = (n) => String(n).padStart(2, '0');
        return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
    } catch {
        return '';
    }
}

watch(
    () => [props.show, props.job],
    () => {
        if (!props.show) return;
        error.value = '';
        if (simple.value) {
            preset.value = props.job?.preset ?? null;
            savedPreset.value = props.job?.preset ?? null;
            activeLocal.value = !!props.job?.enabled;
            return;
        }
        const parsed = parseScheduleToBuilder(props.job);
        unrepresentable.value = parsed === null;
        form.value = parsed ?? blankForm();
    },
    { immediate: true },
);

function toggleDay(d) {
    const i = form.value.days.indexOf(d);
    if (i === -1) form.value.days.push(d);
    else form.value.days.splice(i, 1);
}

// Canonical IANA zone list straight from the browser, so the dropdown can only
// produce values the server accepts (FormRequest `timezone` + timezone_identifiers_list()).
// Falls back to a curated shortlist on older browsers, and always includes the job's
// current zone so it stays selectable.
const FALLBACK_TZS = [
    'UTC', 'America/New_York', 'America/Chicago', 'America/Denver', 'America/Los_Angeles',
    'America/Sao_Paulo', 'Europe/London', 'Europe/Paris', 'Europe/Berlin', 'Europe/Bratislava',
    'Africa/Johannesburg', 'Asia/Dubai', 'Asia/Kolkata', 'Asia/Singapore', 'Asia/Tokyo',
    'Australia/Sydney',
];
const timezones = computed(() => {
    let list = [];
    try {
        if (typeof Intl.supportedValuesOf === 'function') list = Intl.supportedValuesOf('timeZone');
    } catch { /* unsupported - use fallback */ }
    if (!list.length) list = FALLBACK_TZS;
    if (form.value.tz && !list.includes(form.value.tz)) list = [form.value.tz, ...list];
    return list;
});

// The interval input's lower bound depends on the unit: 30 for minutes, 1 for hours.
const minInterval = computed(() => (form.value.frequency === 'every_minutes' ? MIN_EVERY_MINUTES : 1));

// Switching to minutes should never leave a below-floor value sitting in the field.
watch(() => form.value.frequency, (freq) => {
    if (freq === 'every_minutes' && form.value.interval < MIN_EVERY_MINUTES) {
        form.value.interval = MIN_EVERY_MINUTES;
    }
    if (freq === 'hourly' && form.value.interval < 1) {
        form.value.interval = 1;
    }
});

const canSave = computed(() => {
    if (unrepresentable.value || !props.job) return false;
    const f = form.value;
    if (f.frequency === 'daily') return !!f.time && !!f.tz;
    if (f.frequency === 'weekly') return !!f.time && !!f.tz && f.days.length > 0;
    if (f.frequency === 'hourly') return f.interval >= 1;
    if (f.frequency === 'every_minutes') return f.interval >= MIN_EVERY_MINUTES;
    if (f.frequency === 'once') return !!f.at;
    return false;
});

function payload() {
    const f = form.value;
    const base = { frequency: f.frequency };
    if (f.frequency === 'daily') return { ...base, time: f.time, tz: f.tz };
    if (f.frequency === 'weekly') return { ...base, time: f.time, tz: f.tz, days: [...f.days].sort((a, b) => a - b) };
    if (f.frequency === 'hourly' || f.frequency === 'every_minutes') return { ...base, interval: Number(f.interval) };
    if (f.frequency === 'once') return { ...base, at: f.at };
    return base;
}

function save() {
    if (!canSave.value || processing.value) return;
    processing.value = true;
    error.value = '';
    router.patch(
        route('employees.jobs.update', { employee: props.employee.id, job: props.job.id }),
        payload(),
        {
            preserveScroll: true,
            onSuccess: () => { emit('saved'); emit('close'); },
            onError: (errors) => {
                error.value = errors.job || Object.values(errors)[0] || 'Could not update the schedule.';
            },
            onFinish: () => { processing.value = false; },
        },
    );
}

// ── Simple variant: preset save (auto-activates) + pause/resume ─────────────

// Save persists the cadence only — it's live only once the user actually picks a
// different preset than the one the job already runs on. Pausing/resuming is the
// separate toggle CTA.
const canSaveSimple = computed(() => !!preset.value && !!props.job && preset.value !== savedPreset.value);

function saveSimple() {
    if (!canSaveSimple.value || processing.value) return;
    processing.value = true;
    error.value = '';
    router.patch(
        route('employees.jobs.update', { employee: props.employee.id, job: props.job.id }),
        { simple: true, frequency: preset.value },
        {
            preserveScroll: true,
            onSuccess: () => { emit('saved'); emit('close'); },
            onError: (errors) => {
                error.value = errors.frequency || Object.values(errors)[0] || 'Could not update the frequency.';
            },
            onFinish: () => { processing.value = false; },
        },
    );
}

function toggleActive() {
    if (!props.job || toggling.value) return;
    toggling.value = true;
    error.value = '';
    const name = activeLocal.value ? 'employees.jobs.disable' : 'employees.jobs.enable';
    router.post(
        route(name, { employee: props.employee.id, job: props.job.id }),
        {},
        {
            preserveScroll: true,
            onSuccess: () => { activeLocal.value = !activeLocal.value; emit('saved'); },
            onError: (errors) => {
                error.value = Object.values(errors)[0] || 'Could not update the job.';
            },
            onFinish: () => { toggling.value = false; },
        },
    );
}
</script>

<template>
    <Modal v-if="simple" :show="show" max-width="lg" @close="emit('close')">
        <div class="relative p-6">
            <button
                type="button"
                class="absolute right-4 top-4 rounded-md p-1 text-gray-400 transition hover:bg-gray-100 hover:text-gray-700"
                aria-label="Close"
                @click="emit('close')"
            ><X class="h-5 w-5" /></button>

            <h2 class="dash-h2 pr-8">{{ simpleTitle }}</h2>
            <p class="dash-sub mt-1">{{ simpleSubtitle }}</p>

            <div class="mt-5">
                <div class="flex flex-wrap gap-2">
                    <button
                        v-for="opt in PRESETS"
                        :key="opt.value"
                        type="button"
                        class="dash-btn dash-btn--sm"
                        :class="preset === opt.value ? 'dash-btn--solid' : 'dash-btn--ghost'"
                        @click="preset = opt.value"
                    >{{ opt.label }}</button>
                </div>
            </div>

            <p v-if="error" class="mt-3 text-[13px] font-bold" style="color:#dc2626;">{{ error }}</p>

            <!-- Two independent CTAs: pause/resume the task, and save a cadence change. -->
            <div class="mt-6 flex items-center justify-between gap-3 border-t border-gray-100 pt-4">
                <button type="button" class="dash-btn dash-btn--ghost dash-btn--sm" :disabled="toggling" @click="toggleActive">
                    {{ toggling ? '…' : (activeLocal ? 'Pause' : 'Unpause') }}
                </button>
                <button
                    type="button"
                    class="dash-btn dash-btn--accent dash-btn--sm"
                    :disabled="!canSaveSimple || processing"
                    @click="saveSimple"
                >{{ processing ? 'Saving…' : 'Save' }}</button>
            </div>
        </div>
    </Modal>

    <Modal v-else :show="show" max-width="lg" @close="emit('close')">
        <div class="p-6">
            <h2 class="dash-h1 text-[20px]">Edit schedule</h2>
            <p class="dash-sub mt-1">{{ job?.name }}</p>

            <div v-if="unrepresentable" class="mt-5 p-4 text-[13px]" style="border:1px solid #000; background:#f6f6f6;">
                This schedule was set up by your agent and is too custom to edit here.
                Ask your agent in chat to change it - or pause it below.
            </div>

            <div v-else class="mt-5 space-y-5">
                <div>
                    <label class="dash-label">Frequency</label>
                    <div class="mt-2 flex flex-wrap gap-2">
                        <button
                            v-for="opt in FREQUENCIES"
                            :key="opt.value"
                            type="button"
                            class="dash-btn dash-btn--sm"
                            :class="form.frequency === opt.value ? 'dash-btn--solid' : 'dash-btn--ghost'"
                            @click="form.frequency = opt.value"
                        >{{ opt.label }}</button>
                    </div>
                </div>

                <!-- Daily / Weekly: time (+ days) + timezone -->
                <div v-if="form.frequency === 'daily' || form.frequency === 'weekly'" class="space-y-4">
                    <div v-if="form.frequency === 'weekly'">
                        <label class="dash-label">Days</label>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <button
                                v-for="(label, d) in DAY_LABELS"
                                :key="d"
                                type="button"
                                class="dash-btn dash-btn--sm"
                                :class="form.days.includes(d) ? 'dash-btn--solid' : 'dash-btn--ghost'"
                                @click="toggleDay(d)"
                            >{{ label }}</button>
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-4">
                        <div>
                            <label class="dash-label">Time</label>
                            <input v-model="form.time" type="time" class="dash-input mt-2" style="width:140px;" />
                        </div>
                        <div class="min-w-0 flex-1">
                            <label class="dash-label">Timezone</label>
                            <select v-model="form.tz" class="dash-select mt-2">
                                <option v-for="tz in timezones" :key="tz" :value="tz">{{ tz }}</option>
                            </select>
                        </div>
                    </div>
                </div>

                <!-- Hourly / Every N minutes -->
                <div v-else-if="form.frequency === 'hourly' || form.frequency === 'every_minutes'">
                    <label class="dash-label">Run every</label>
                    <div class="mt-2 flex items-center gap-2">
                        <input v-model.number="form.interval" type="number" :min="minInterval" max="1000" class="dash-input" style="width:100px;" />
                        <span class="text-[13px]">{{ form.frequency === 'hourly' ? 'hour(s)' : 'minute(s)' }}</span>
                    </div>
                    <p v-if="form.frequency === 'every_minutes'" class="dash-sub mt-2 text-[12px]">
                        Minimum every {{ MIN_EVERY_MINUTES }} minutes. For faster cadences, use Hourly.
                    </p>
                </div>

                <!-- Once -->
                <div v-else-if="form.frequency === 'once'">
                    <label class="dash-label">Date &amp; time</label>
                    <input v-model="form.at" type="datetime-local" class="dash-input mt-2" />
                </div>

                <p v-if="error" class="text-[13px] font-bold" style="color:#dc2626;">{{ error }}</p>
            </div>

            <div class="mt-6 flex justify-end gap-3">
                <button type="button" class="dash-btn dash-btn--ghost dash-btn--sm" @click="emit('close')">Cancel</button>
                <button
                    v-if="!unrepresentable"
                    type="button"
                    class="dash-btn dash-btn--accent dash-btn--sm"
                    :disabled="!canSave || processing"
                    @click="save"
                >{{ processing ? 'Saving…' : 'Save schedule' }}</button>
            </div>
        </div>
    </Modal>
</template>
