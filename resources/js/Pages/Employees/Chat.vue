<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref, computed, watch, nextTick, onMounted, onUnmounted } from 'vue';
import { FileText, SquarePen, ArrowUp, Search, X, Sparkles, Gauge, Lightbulb, Users, Pentagon, Palette, Compass, Copy, Check, ThumbsUp, ThumbsDown, ChevronDown, SlidersHorizontal } from 'lucide-vue-next';
import AssistantBlocks from './Partials/AssistantBlocks.vue';
import Composer from './Partials/Composer.vue';
import GoalHeader from './Partials/GoalHeader.vue';
import { reconcilePoll } from '@/lib/chatPoll';
import { csrfHeaders } from '@/lib/csrf';
import { pendingLabel } from '@/lib/turnPending';
import { marked } from 'marked';
import DOMPurify from 'dompurify';

// User-authored chat text renders as markdown too, matching the assistant
// bubble (marked + DOMPurify, GFM with soft line breaks).
marked.setOptions({ gfm: true, breaks: true });
const renderMarkdown = (text) => DOMPurify.sanitize(marked.parse(text ?? '', { async: false }));

// Category icons resolved by name from the capability payload.
const CATEGORY_ICONS = { Gauge, Lightbulb, Users, Pentagon, Palette, Compass };

const props = defineProps({
    employee: Object,
    suspended: { type: Boolean, default: false },
    slack_connected: { type: Boolean, default: false },
    integrations: { type: Array, default: () => [] },
    capabilities: { type: Array, default: () => [] },
    conversations: { type: Array, default: () => [] },
    active_conversation_id: { type: Number, default: null },
    goal_state: { type: Object, default: null },
    history: { type: Array, default: () => [] },
    last_message_id: { type: Number, default: 0 },
    initialPrompt: { type: String, default: null },
});

// ── Composer integration icons (connected providers with a known logo) ──
const INTEGRATION_LOGOS = {
    slack: '/images/slack.png',
    meta_ads: '/images/meta.svg',
    tiktok_ads: '/images/tiktok.svg',
    tiktok_commercial: '/images/tiktok.svg',
    google_ads: '/images/google-ads.svg',
    google_sheets: '/images/google-sheets.svg',
    klaviyo: '/images/klaviyo.webp',
    notion: '/images/notion.svg',
    pinterest: '/images/pinterest.svg',
    bing_ads: '/images/bing.svg',
    shopify: '/images/shopify-bag.svg',
};
const INTEGRATION_LABELS = {
    slack: 'Slack', meta_ads: 'Meta', tiktok_ads: 'TikTok', tiktok_commercial: 'TikTok',
    google_ads: 'Google Ads', google_sheets: 'Google Sheets', klaviyo: 'Klaviyo',
    notion: 'Notion', pinterest: 'Pinterest', bing_ads: 'Bing', shopify: 'Shopify',
};
const composerIntegrations = computed(() => {
    const seen = new Set();
    const out = [];
    for (const p of props.integrations) {
        if (p === 'slack') continue; // Slack hidden from UI
        const logo = INTEGRATION_LOGOS[p];
        if (!logo || seen.has(logo)) continue;
        seen.add(logo);
        out.push({ provider: p, logo, label: INTEGRATION_LABELS[p] ?? p });
        if (out.length >= 5) break;
    }
    return out;
});

// ── conversations ──
const conversations = ref([...props.conversations]);
const activeId = ref(props.active_conversation_id);

// Goal + todo card state. Seeded from the server prop, kept live by the poll
// (update_todo ticks items mid-turn) and re-synced when Inertia swaps the
// active conversation's props on navigation.
const goalState = ref(props.goal_state);
watch(() => props.goal_state, (v) => { goalState.value = v; });

function normalize(m) {
    const base = { id: m.id, role: m.role, text: m.text, at: m.gateway_timestamp ? Date.parse(m.gateway_timestamp) : null };
    if (m.role === 'assistant') {
        base.blocks = (m.blocks && m.blocks.length) ? m.blocks : (m.text ? [{ kind: 'text', text: m.text }] : []);
        // Collapse duplicate goal blocks in already-persisted turns (pre-ENG-547
        // in-place update) to the FIRST one, so historical threads show a single
        // goal pinned at the position where it was first set.
        const goals = base.blocks.filter((x) => x.kind === 'goal');
        if (goals.length > 1) base.blocks = base.blocks.filter((x) => x.kind !== 'goal' || x === goals[0]);
        // A turn still being produced server-side (ADR-0019 / ADR-0041 §G Option
        // A): render it as live and rejoin it via the tail endpoint. `queued` and
        // `waiting` are the new pre-producing states (a dispatched turn awaiting a
        // worker / an admission slot); `streaming` is producing. Any other value
        // is settled.
        base.runStatus = m.run_status || null;
        base.streaming = ['queued', 'waiting', 'streaming'].includes(m.run_status);
        // Why a settled turn has no answer: 'interrupted' (reaper settled a dead
        // producer, ENG-592), 'abandoned' (reaped while still queued) or
        // 'dispatch-failed' (never enqueued). See UNDELIVERED_LABELS.
        base.failedReason = m.failed_reason || null;
    }
    return base;
}
const messages = ref(props.history.map(normalize));
const lastSeenId = ref(props.last_message_id || 0);

// Slack, cron, internal, heartbeat and subagent threads are hidden from the UI.
const HIDDEN_SOURCES = ['heartbeat', 'subagent', 'slack', 'cron', 'internal'];
const activeConversation = computed(() => conversations.value.find((c) => c.id === activeId.value) ?? null);
// Webchat threads are writable, and so are `scheduled` per-job threads (ENG-617)
// — replying there gives the agent follow-up context for the same recurring run.
const WRITABLE_SOURCES = ['webchat', 'scheduled'];
const canWrite = computed(() => !activeConversation.value || (WRITABLE_SOURCES.includes(activeConversation.value.source) && !activeConversation.value.is_read_only));
// Chats filter: Direct = webchat (chats the user typed); Background = every other
// visible thread the agent ran on its own (dispatch/first-plan, scheduled, …).
const CHAT_FILTER_OPTIONS = [
    { key: 'all', label: 'All chats' },
    { key: 'direct', label: 'Direct' },
    { key: 'background', label: 'Background' },
];
// Chats filter defaults to Direct (webchat), but a deep link / reload can land on
// a non-webchat active thread (dispatch/first-plan, scheduled) — Direct would then
// exclude the very thread shown in the main pane, so the rail reads "No chats yet"
// with no active row. Reconcile the initial filter with the active thread's source:
// non-webchat → All chats so the active row is present.
const chatFilter = ref((() => {
    const active = props.conversations.find((c) => c.id === props.active_conversation_id);
    return active && active.source !== 'webchat' ? 'all' : 'direct';
})());
const filterOpen = ref(false);
const filterBtnRef = ref(null);
const filterPanelRef = ref(null);
function setChatFilter(key) {
    chatFilter.value = key;
    filterOpen.value = false;
}
function onFilterDocClick(e) {
    if (!filterOpen.value) return;
    const b = filterBtnRef.value, p = filterPanelRef.value;
    if (b && b.contains(e.target)) return;
    if (p && p.contains(e.target)) return;
    filterOpen.value = false;
}
const visibleConversations = computed(() => {
    const base = conversations.value.filter((c) => !HIDDEN_SOURCES.includes(c.source));
    if (chatFilter.value === 'direct') return base.filter((c) => c.source === 'webchat');
    if (chatFilter.value === 'background') return base.filter((c) => c.source !== 'webchat');
    return base;
});

// ── Assistant message actions: copy / like / dislike ──
// Copy is fully functional; like/dislike hold local state only (no feedback
// endpoint yet) - persisted per turn in localStorage so it survives reloads.
const copiedId = ref(null);
let copiedTimer = null;
function assistantText(m) {
    return (m.blocks || [])
        .filter((b) => b.kind === 'text' && b.text)
        .map((b) => b.text)
        .join('\n\n')
        .trim();
}
async function copyMessage(m) {
    const text = assistantText(m);
    if (!text) return;
    try {
        await navigator.clipboard.writeText(text);
        copiedId.value = m.id ?? m;
        clearTimeout(copiedTimer);
        copiedTimer = setTimeout(() => { copiedId.value = null; }, 1600);
    } catch { /* clipboard unavailable */ }
}
// Which turns the user has already rated (persisted so the active thumb stays
// lit across reloads); the authoritative record lives in the DB.
const FEEDBACK_KEY = `chat:feedback:${props.employee?.id}`;
const feedback = ref((() => {
    if (typeof window === 'undefined') return {};
    try { return JSON.parse(localStorage.getItem(FEEDBACK_KEY) || '{}'); } catch { return {}; }
})());

// Negative-feedback issue categories (values must match the controller's
// FEEDBACK_ISSUE_TYPES allow-list).
const FEEDBACK_ISSUES = [
    { value: 'inaccurate', label: 'Inaccurate or misleading' },
    { value: 'not_followed', label: "Didn't follow instructions" },
    { value: 'unhelpful', label: 'Unhelpful or off-topic' },
    { value: 'over_refusal', label: "Refused when it shouldn't have" },
    { value: 'offensive', label: 'Offensive or inappropriate' },
    { value: 'other', label: 'Other' },
];

// The feedback modal (thumbs up/down open it; submit posts to the backend).
const fb = ref({ open: false, sentiment: null, messageId: null, issueType: '', details: '', saving: false });
function openFeedback(m, sentiment) {
    if (m.id == null) return;
    fb.value = { open: true, sentiment, messageId: m.id, issueType: '', details: '', saving: false };
}
function closeFeedback() { fb.value = { ...fb.value, open: false }; }
async function submitFeedback() {
    const { sentiment, messageId, issueType, details } = fb.value;
    if (messageId == null || fb.value.saving) return;
    fb.value = { ...fb.value, saving: true };
    try {
        const res = await fetch(route('employees.chat.feedback', props.employee.id), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', ...csrfHeaders(), 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({
                message_id: messageId,
                sentiment,
                issue_type: sentiment === 'negative' && issueType ? issueType : null,
                details: details.trim() || null,
            }),
        });
        if (!res.ok) throw new Error('feedback failed');
        const next = { ...feedback.value, [messageId]: sentiment };
        feedback.value = next;
        try { localStorage.setItem(FEEDBACK_KEY, JSON.stringify(next)); } catch { /* storage unavailable */ }
        fb.value = { ...fb.value, open: false, saving: false };
    } catch {
        fb.value = { ...fb.value, saving: false };
    }
}

// ── Draggable rail width (desktop only), persisted per employee ──
const RAIL_WIDTH_KEY = `chat:rail:${props.employee?.id}`;
const RAIL_MIN = 200;
const RAIL_MAX = 460;
const RAIL_DEFAULT = 236;
const railWidth = ref((() => {
    if (typeof window === 'undefined') return RAIL_DEFAULT;
    const raw = Number(localStorage.getItem(RAIL_WIDTH_KEY));
    return raw >= RAIL_MIN && raw <= RAIL_MAX ? raw : RAIL_DEFAULT;
})());
const isDesktop = ref(false);
let railMq = null;
function onRailMqChange(e) { isDesktop.value = e.matches; }
let railStartX = 0;
let railStartW = RAIL_DEFAULT;
function onRailResize(e) {
    railWidth.value = Math.max(RAIL_MIN, Math.min(RAIL_MAX, railStartW + (e.clientX - railStartX)));
}
function endRailResize() {
    window.removeEventListener('mousemove', onRailResize);
    window.removeEventListener('mouseup', endRailResize);
    document.body.style.userSelect = '';
    try { localStorage.setItem(RAIL_WIDTH_KEY, String(railWidth.value)); } catch { /* storage unavailable */ }
}
function startRailResize(e) {
    railStartX = e.clientX;
    railStartW = railWidth.value;
    window.addEventListener('mousemove', onRailResize);
    window.addEventListener('mouseup', endRailResize);
    document.body.style.userSelect = 'none';
}

// Reopened a thread whose last turn is the user's, while the agent is still
// working the run server-side (you navigated away mid-run and came back). Shows
// a live "working…" state that clears the moment the reconciler backfills the
// answer via poll. `working` is an exact signal (a VM run is open), so this
// never spins forever on a turn that actually finished or failed.
const awaitingReply = computed(() => {
    if (sending.value) return false;
    const last = messages.value[messages.value.length - 1];
    if (!last || last.role !== 'user') return false;
    return activeConversation.value?.working === true;
});

function selectConversation(id) {
    if (id === activeId.value) return;
    detach();
    router.visit(route('employees.chat', { employee: props.employee.id, conversation: id }), { preserveScroll: true });
}
// ArrowUp/ArrowDown move the selection through the chat rail and open the
// neighbour, mirroring a click. Ignored while typing (the composer owns its own
// arrows), while a modal is open, or with a modifier held.
function onRailArrowKey(e) {
    if (e.key !== 'ArrowUp' && e.key !== 'ArrowDown') return;
    if (e.metaKey || e.ctrlKey || e.altKey || e.shiftKey) return;
    if (libraryOpen.value || fb.value.open) return;
    const el = document.activeElement;
    if (el && (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT' || el.isContentEditable)) return;

    const list = visibleConversations.value;
    if (!list.length) return;
    e.preventDefault();

    const idx = list.findIndex((c) => c.id === activeId.value);
    let next;
    if (idx === -1) next = e.key === 'ArrowDown' ? 0 : list.length - 1;
    else if (e.key === 'ArrowDown') next = Math.min(idx + 1, list.length - 1);
    else next = Math.max(idx - 1, 0);

    const target = list[next];
    if (target) selectConversation(target.id);
}
function newChat() {
    detach();
    router.visit(route('employees.chat', { employee: props.employee.id, new: 1 }), { preserveScroll: true });
    activeId.value = null;
    messages.value = [];
    lastSeenId.value = 0;
    error.value = '';
    draft.value = '';
}
function upsertConversation(conv) {
    const existing = conversations.value.find((c) => c.id === conv.id);
    if (existing) Object.assign(existing, conv);
    else conversations.value.unshift({ id: conv.id, title: conv.title, source: 'webchat', is_read_only: false, is_synced: false, working: false, last_activity_at: new Date().toISOString() });
}

// ── composer state ──
const draft = ref('');
// Card context handed over by a pre-fill action step (ENG-559): attached to the
// next send so the agent gets it, without cluttering the visible composer.
// `prefillLabel` is the visible chip that tells the user the context is attached.
const prefillContext = ref('');
const prefillLabel = ref('');
function clearPrefillContext() { prefillContext.value = ''; prefillLabel.value = ''; }
const sending = ref(false);
const error = ref('');
const scroller = ref(null);
// The docked overlay (GoalHeader + Composer) is position:absolute, so it floats
// on top of the scroll area and the thread can't "see" it. We measure its real
// height and reserve exactly that much bottom padding on the thread, so the last
// turn always sits fully ABOVE the dock (never behind it) no matter how tall
// the goal+todo card grows when expanded. Replaces the old static 250px guess.
const composerWrap = ref(null);
const dockHeight = ref(160);
let dockRO = null;
// Auto-follow only while the user is at/near the bottom. The moment they scroll
// up we release the lock so a streaming answer never yanks them back down; we
// re-engage when they return to the bottom. (ENG-541)
const stickToBottom = ref(true);
function onScroll() {
    const el = scroller.value;
    if (!el) return;
    stickToBottom.value = (el.scrollHeight - el.scrollTop - el.clientHeight) < 60;
}
// Keep the thread's reserved bottom clearance in sync with the docked overlay's
// live height (grows when the goal+todo card is expanded, shrinks when collapsed
// or absent). Re-observes when the dock mounts/unmounts (v-if on messages).
watch(composerWrap, (el) => {
    dockRO?.disconnect();
    if (!el) { dockHeight.value = 0; return; }
    if (typeof ResizeObserver === 'undefined') { dockHeight.value = el.offsetHeight; return; }
    dockRO = new ResizeObserver(() => {
        const wasStuck = stickToBottom.value;
        dockHeight.value = el.offsetHeight;
        // If the dock grew while pinned to the bottom, keep the last turn in view.
        if (wasStuck) scrollToBottom();
    });
    dockRO.observe(el);
    dockHeight.value = el.offsetHeight;
});
let controller = null;      // active send() stream
// One tail per live turn, keyed by assistant message id (ENG-833). A single
// shared controller used to be enough because a thread could only ever hold one
// live turn; now that a second ask queues behind the first, attaching the new
// turn's tail must NOT abort the running one's — the 4s poll only appends rows
// past its cursor, so an aborted tail freezes that bubble until a reload.
const tails = new Map();

// A turn is in progress when we're sending OR an assistant turn in the open
// thread is still live server-side (queued / waiting / streaming, incl. a
// resumed run). This drives the composer's Stop affordance — it no longer blocks
// sending, because a second ask is now queued behind the first (ENG-833).
const busy = computed(() => sending.value || messages.value.some((m) => m.role === 'assistant' && m.streaming));

const images = ref([]);   // { name, url(dataURL) }
const docs = ref([]);     // { name, path, uploading }
const dragOver = ref(false);
const MAX_IMAGES = 4;
const MAX_IMG_BYTES = 4 * 1024 * 1024;
const MAX_DOC_BYTES = 100 * 1024 * 1024;

async function scrollToBottom(force = false) {
    // Streaming/poll callers pass nothing and are ignored once the user scrolls
    // up; the user's own send passes force to always snap down. (ENG-541)
    if (force) stickToBottom.value = true;
    else if (!stickToBottom.value) return;
    await nextTick();
    if (scroller.value) scroller.value.scrollTop = scroller.value.scrollHeight;
}

function timeAgo(ts) {
    if (!ts) return '';
    const s = Math.round((Date.now() - ts) / 1000);
    if (s < 45) return 'just now';
    const m = Math.round(s / 60);
    if (m < 60) return m === 1 ? 'a minute ago' : `${m} minutes ago`;
    const h = Math.round(m / 60);
    if (h < 24) return h === 1 ? 'an hour ago' : `${h} hours ago`;
    const d = Math.round(h / 24);
    if (d < 30) return d === 1 ? 'a day ago' : `${d} days ago`;
    return new Date(ts).toLocaleDateString([], { month: 'short', day: 'numeric' });
}

function addFiles(list) {
    for (const f of Array.from(list || [])) {
        if (f.type.startsWith('image/')) addImage(f);
        else uploadDoc(f);
    }
}
function addImage(f) {
    if (images.value.length >= MAX_IMAGES) { error.value = `Up to ${MAX_IMAGES} images per message.`; return; }
    if (f.size > MAX_IMG_BYTES) { error.value = `${f.name} is over 4MB.`; return; }
    // Show a local thumbnail immediately (data URL) AND upload the file to the
    // agent's media/inbound dir so the agent can actually read it by path - the
    // inline data-URL path to /v1 isn't consumed the way the Slack ingress is,
    // which is why chat images "weren't seen". (ENG-531)
    const item = { name: f.name, url: null, path: null, uploading: true };
    images.value.push(item);
    const reader = new FileReader();
    reader.onload = () => { item.url = reader.result; };
    reader.readAsDataURL(f);
    uploadImage(f, item);
}
async function uploadImage(f, item) {
    const fd = new FormData();
    fd.append('file', f);
    try {
        const res = await fetch(route('employees.chat.upload', props.employee.id), {
            method: 'POST', headers: { ...csrfHeaders(), 'X-Requested-With': 'XMLHttpRequest' }, body: fd,
        });
        const d = await res.json().catch(() => ({}));
        if (!res.ok) { error.value = d.message ?? 'Upload failed.'; images.value = images.value.filter((x) => x !== item); return; }
        item.path = d.path; item.uploading = false;
    } catch { error.value = 'Upload failed.'; images.value = images.value.filter((x) => x !== item); }
}
async function uploadDoc(f) {
    if (f.size > MAX_DOC_BYTES) { error.value = `${f.name} is over 100MB.`; return; }
    docs.value.push({ name: f.name, path: null, uploading: true });
    const item = docs.value[docs.value.length - 1];
    const fd = new FormData();
    fd.append('file', f);
    try {
        const res = await fetch(route('employees.chat.upload', props.employee.id), {
            method: 'POST', headers: { ...csrfHeaders(), 'X-Requested-With': 'XMLHttpRequest' }, body: fd,
        });
        const d = await res.json().catch(() => ({}));
        if (!res.ok) { error.value = d.message ?? 'Upload failed.'; docs.value = docs.value.filter((x) => x !== item); return; }
        item.path = d.path; item.uploading = false;
    } catch { error.value = 'Upload failed.'; docs.value = docs.value.filter((x) => x !== item); }
}
function removeImage(i) { images.value.splice(i, 1); }
function removeDoc(i) { docs.value.splice(i, 1); }
function onDrop(e) { e.preventDefault(); dragOver.value = false; if (props.suspended) return; addFiles(e.dataTransfer?.files); }
function onPaste(e) {
    const imgs = [];
    for (const it of e.clipboardData?.items || []) if (it.type.startsWith('image/')) { const f = it.getAsFile(); if (f) imgs.push(f); }
    if (imgs.length) { e.preventDefault(); imgs.forEach(addImage); }
}

let pollTimer = null;
async function pollOnce() {
    if (!activeId.value || document.hidden) return;
    try {
        const res = await fetch(route('employees.chat.poll', { employee: props.employee.id, conversation_id: activeId.value, after: lastSeenId.value }), { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
        if (!res.ok) return;
        const data = await res.json();
        // Pure decision layer (see lib/chatPoll.js). The goal card is reconciled
        // even mid-turn — the SSE stream doesn't carry goal_state, so this poll
        // is the only thing that moves the pinned card while a turn is live.
        // Transcript + live status stay gated on `sending` (the SSE stream owns
        // them mid-turn; appending polled rows now would duplicate the streaming
        // assistant message).
        const plan = reconcilePoll(data, {
            sending: sending.value,
            lastSeenId: lastSeenId.value,
            existingIds: messages.value.map((x) => x.id),
        });
        if (plan.goal.changed) goalState.value = plan.goal.value;
        // Keep the reopened thread's live status fresh so the "working…" state
        // appears/clears as the VM run progresses and reconciles.
        const conv = activeConversation.value;
        if (conv) {
            if (plan.working !== undefined) conv.working = plan.working;
            if (plan.isSynced !== undefined) conv.is_synced = plan.isSynced;
        }
        lastSeenId.value = plan.lastSeenId;
        for (const m of plan.messages) messages.value.push(normalize(m));
        if (plan.scroll) await scrollToBottom();
    } catch { /* transient */ }
}

// ── streaming reducer - mirrors the server-side accumulateBlock ──
function normToolName(name) { return String(name || '').toLowerCase().replace(/[^a-z]/g, ''); }
// create_goal (name humanized by the gateway) → a goal block. It's the ONLY goal
// op shown; a new goal supersedes the old one at its point in the timeline. (ENG-547)
function isGoalWrite(name) { return normToolName(name) === 'creategoal'; }
// get_goal (a silent read), update_goal (a legacy recap), and update_todo (ticks
// one item - the goal card moves via poll, not a tool row) are hidden - never a
// block. The server already filters them from the live stream; this mirrors it so
// a directly-injected event can't slip through.
const hiddenGoalIds = new Set();
function isGoalHidden(name) { const n = normToolName(name); return n === 'getgoal' || n === 'updategoal' || n === 'updatetodo'; }
function applyEvent(asst, evt) {
    const b = asst.blocks;
    const last = b.length ? b[b.length - 1] : null;
    const type = evt.type || (evt.delta != null ? 'text' : null);
    if (type === 'thinking') {
        if (last && last.kind === 'thinking' && !last.done) last.text += evt.delta || '';
        else b.push({ kind: 'thinking', text: evt.delta || '', done: false });
    } else if (type === 'thinking_end') {
        if (last && last.kind === 'thinking') last.done = true;
    } else if (type === 'tool_start') {
        // final_message_only: text emitted right before a tool was interim
        // narration, not the answer — drop it so only the final answer (the
        // text after the last tool) survives. Mirrors the server reducer.
        if (props.employee?.final_message_only && last && last.kind === 'text') b.pop();
        if (isGoalHidden(evt.name)) {
            if (evt.id != null) hiddenGoalIds.add(evt.id);   // drop its tool_end too
        } else if (isGoalWrite(evt.name)) {
            // Re-issued goal updates the SAME block IN PLACE: the agent re-calls
            // create_goal mid-turn to tick todos, and the goal must keep its one
            // position in the timeline (where first set) rather than jumping to
            // the bottom each time (which read as it vanishing and reappearing
            // lower down). (ENG-547)
            const g = b.find((x) => x.kind === 'goal');
            if (g) g.text = evt.query || '';
            else b.push({ kind: 'goal', id: evt.id || ('g' + b.length), text: evt.query || '' });
        } else {
            b.push({ kind: 'tool', id: evt.id || ('t' + b.length), name: evt.name || 'Working…', action: evt.action ?? null, status: 'running', query: evt.query ?? null, entities: [] });
        }
    } else if (type === 'tool_end') {
        if (hiddenGoalIds.has(evt.id)) return;
        const t = b.find((x) => x.kind === 'tool' && x.id === evt.id);
        if (t) { t.status = evt.status || 'done'; if (evt.query != null) t.query = evt.query; if (Array.isArray(evt.entities)) t.entities = evt.entities; }
    } else if (type === 'text') {
        if (last && last.kind === 'text') last.text += evt.delta || '';
        else b.push({ kind: 'text', text: evt.delta || '' });
    } else if (type === 'file') {
        // The fifth block kind (ADR-0024 §40): a delivered file card. `path` is
        // durable; `url` is a fresh signed link (server re-signs on replay).
        b.push({ kind: 'file', id: evt.id || ('f' + b.length), name: evt.name || 'file', size: evt.size || 0, path: evt.path || '', url: evt.url || '' });
    }
}

// Parse an SSE body, invoking onEvent per `data:` frame. Shared by the send
// stream and the resume tail.
async function readSse(res, onEvent) {
    const reader = res.body.getReader();
    const decoder = new TextDecoder();
    let buf = '';
    for (;;) {
        const { value, done } = await reader.read();
        if (done) break;
        buf += decoder.decode(value, { stream: true });
        let nl;
        while ((nl = buf.indexOf('\n\n')) !== -1) {
            const frame = buf.slice(0, nl); buf = buf.slice(nl + 2);
            const line = frame.split('\n').find((l) => l.startsWith('data:'));
            if (!line) continue;
            let evt; try { evt = JSON.parse(line.slice(5).trim()); } catch { continue; }
            onEvent(evt);
        }
    }
}

// A turn is "live" (not yet settled) in any of the three non-terminal states:
// queued (dispatched, awaiting a worker), waiting (admission slot busy - the
// "waiting for your agent" state), or streaming (producing). Only these keep the
// loader/spinner up and the tail attached. (ADR-0041 §G)
const LIVE_STATUSES = ['queued', 'waiting', 'streaming'];
const isLive = (s) => LIVE_STATUSES.includes(s);

// The loader label for a turn queued behind another one (ENG-833) — the rule
// lives in lib/turnPending.js so its branches are unit-tested without a browser.
const loaderLabel = (i) => pendingLabel(messages.value, i);

// Rejoin a turn being produced server-side (ADR-0019 / ADR-0041 §G Option A): the
// browser streams snapshots of the assistant row from dispatch (queued) through
// producing (streaming) until it finalizes. Read-only - it never drives the turn,
// so leaving the page never loses the answer. A single tail window caps at the
// server's stale window (~180s); a longer queue wait is covered by re-opening the
// tail while the turn stays live.
async function attachTail(asst) {
    if (!asst || !asst.id || !activeId.value) return;
    // Keyed on the id we attached with: re-attaching the SAME turn replaces its
    // own tail, while a sibling turn's tail keeps running untouched.
    const key = asst.id;
    tails.get(key)?.abort();
    const myController = new AbortController();
    tails.set(key, myController);
    asst.streaming = true;
    try {
        while (!myController.signal.aborted) {
            const res = await fetch(route('employees.chat.tail', { employee: props.employee.id, conversation_id: activeId.value, message_id: asst.id }), {
                signal: myController.signal, headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!res.ok) break;
            let stillLive = false;
            await readSse(res, (evt) => {
                if (evt.type === 'snapshot') {
                    // queued/waiting snapshots carry no blocks - the empty list
                    // keeps the loader up; the runStatus drives the waiting label.
                    asst.blocks = Array.isArray(evt.blocks) ? evt.blocks : [];
                    asst.runStatus = evt.run_status || asst.runStatus;
                    stillLive = isLive(evt.run_status);
                    asst.streaming = stillLive;
                    scrollToBottom();
                } else if (evt.done) {
                    // Tail ended: settled (complete/failed/cancelled) → stop;
                    // still-live means the tail hit its window while the turn was
                    // queued/waiting/streaming - re-open below to keep watching.
                    asst.runStatus = evt.run_status || null;
                    stillLive = isLive(evt.run_status);
                    asst.streaming = stillLive;
                    if (evt.message_id) { asst.id = evt.message_id; if (evt.message_id > lastSeenId.value) lastSeenId.value = evt.message_id; }
                }
            });
            if (!stillLive) break; // settled - done watching
            // Still live but the tail window closed (a long queue wait or a stale
            // producer): loop to re-open the tail. The server tail blocks up to
            // its stale window, so this is not a tight loop.
        }
    } catch { /* aborted (nav) or network - the poll backstop reconciles */ }
    finally {
        asst.blocks?.forEach((b) => { if (b.kind === 'tool' && b.status === 'running') b.status = 'done'; });
        if (tails.get(key) === myController) tails.delete(key);
    }
}

// On open, rejoin EVERY in-flight turn in the thread (queued / waiting /
// streaming). Plural since ENG-833: a reopened thread can hold a producing turn
// plus an ask queued behind it, and tailing only the last one would leave the
// other bubble frozen (the poll only appends rows past its cursor).
function resumeIfStreaming() {
    if (sending.value) return;
    for (const m of messages.value) {
        if (m.role === 'assistant' && isLive(m.runStatus)) attachTail(m);
    }
}

/**
 * The three ways a turn settles having delivered nothing, mirroring
 * `ChatMessage::UNDELIVERED_REASONS` (which is also what keeps these empty rows
 * in the thread server-side). Each gets a Retry, because in every case the
 * user's message went unanswered - but they say what happened, since "never
 * started" and "died halfway" are different stories.
 */
const UNDELIVERED_LABELS = {
    interrupted: 'Interrupted',
    abandoned: 'Never started',
    'dispatch-failed': 'Could not start',
};
function undeliveredLabel(reason) { return UNDELIVERED_LABELS[reason] || ''; }

/**
 * Retry a turn that delivered nothing (ENG-592): re-submit the nearest preceding
 * user message through the ordinary send flow - the server persists a fresh
 * user+assistant pair (the dead one is already settled).
 */
function retryInterrupted(m) {
    const idx = messages.value.indexOf(m);
    let userText = '';
    for (let i = idx - 1; i >= 0; i--) {
        if (messages.value[i].role === 'user') { userText = messages.value[i].text || ''; break; }
    }
    if (!userText.trim() || sending.value) return;
    m.failedReason = null; // one retry affordance per interruption
    draft.value = userText;
    send();
}

async function send() {
    const text = draft.value.trim();
    const imgUrls = images.value.map((a) => a.url).filter(Boolean);
    // Image paths (uploaded to media/inbound) ride along in `files` so the agent
    // can read them from disk; the inline data-URLs stay as a vision fallback.
    const imgRefs = images.value.filter((a) => a.path).map((a) => ({ path: a.path, name: a.name }));
    const docRefs = docs.value.filter((d) => d.path).map((d) => ({ path: d.path, name: d.name }));
    const fileRefs = [...docRefs, ...imgRefs];
    // Guarded on `sending`, NOT on `busy` (ENG-833). Blocking on `busy` meant that
    // while a turn was live, pressing Enter fell out of this function with no
    // bubble, no error and no request — the second ask silently went nowhere and
    // the user just watched the first turn's loader. `sending` still collapses a
    // double-tap of one draft; the server owns the "how many may queue" policy and
    // hands the draft back via `d.attached` when the thread is full.
    if ((!text && imgUrls.length === 0 && fileRefs.length === 0) || sending.value || props.suspended || !canWrite.value) return;
    if (docs.value.some((d) => d.uploading) || images.value.some((a) => a.uploading)) { error.value = 'Wait for uploads to finish.'; return; }

    error.value = '';
    sending.value = true;
    // Silent pre-fill context (ENG-559): sent to the agent this turn but kept out
    // of the visible user bubble. One-shot - cleared after it rides along.
    const outgoing = prefillContext.value ? `${text}\n\n${prefillContext.value}` : text;
    // Everything the composer is about to be emptied of, kept so the send can be
    // handed back intact if the server turns out to have attached us to an
    // in-flight turn instead of accepting this text (see `d.attached` below).
    const composer = { text, images: images.value, docs: docs.value, context: prefillContext.value, label: prefillLabel.value };
    clearPrefillContext();
    const firstInConvo = messages.value.length === 0;
    const userMsg = { role: 'user', text, at: Date.now(), images: imgUrls.length ? imgUrls : undefined, docs: docRefs.length ? docRefs : undefined };
    messages.value.push(userMsg);
    draft.value = '';
    images.value = [];
    docs.value = [];
    await nextTick(); await scrollToBottom(true);

    messages.value.push({ role: 'assistant', text: '', blocks: [], at: Date.now(), streaming: true, runStatus: 'queued' });
    const asst = messages.value[messages.value.length - 1];

    // Option A (ADR-0041 §C/§G): the POST no longer streams the turn. It
    // dispatches a queued Agents-lane turn and returns 202 with the turn id; we
    // then watch the durable row via the DB-backed tail. Contention is a
    // queued/waiting loader, never a failed send.
    controller = new AbortController();
    let queued = false;
    // Set when the server attached us to a turn already in flight: the row to
    // follow instead of the one we hoped to start.
    let inflight = null;
    try {
        const res = await fetch(route('employees.chat.stream', props.employee.id), {
            method: 'POST', signal: controller.signal,
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', ...csrfHeaders(), 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ message: outgoing, images: imgUrls, files: fileRefs, conversation_id: activeId.value }),
        });
        const d = await res.json().catch(() => ({}));
        if (!res.ok) {
            error.value = d.message ?? d.error ?? 'The agent could not be reached.';
            messages.value = messages.value.filter((m) => m !== asst);
        } else if (d.attached) {
            // The dup guard attached us to a turn already in flight (another tab,
            // or a tail this page lost): this text was NOT persisted and nothing
            // will answer it. Hand the composer back exactly as it was rather than
            // showing a bubble that vanishes on reload, and drop the placeholder -
            // the in-flight turn's own row arrives via the 4s poll.
            messages.value = messages.value.filter((m) => m !== asst && m !== userMsg);
            draft.value = composer.text;
            images.value = composer.images;
            docs.value = composer.docs;
            prefillContext.value = composer.context;
            prefillLabel.value = composer.label;
            error.value = 'Your agent already has a message queued. Send this once it catches up.';
            // Follow that turn if this thread already holds its row, so the tab
            // that tried to send still watches it finish.
            inflight = messages.value.find((m) => m.id === d.assistant_message_id) ?? null;
        } else {
            // Adopt the real conversation + row ids so a reload can tail this exact
            // turn, and advance the poll cursor past the persisted user row so a
            // background poll never re-appends it.
            if (d.conversation) {
                activeId.value = d.conversation.id;
                upsertConversation({ id: d.conversation.id, title: firstInConvo && text ? text.slice(0, 48) : d.conversation.title });
            } else if (d.conversation_id) {
                activeId.value = d.conversation_id;
            }
            if (d.assistant_message_id) { asst.id = d.assistant_message_id; if (d.assistant_message_id > lastSeenId.value) lastSeenId.value = d.assistant_message_id; }
            if (d.user_message_id) { userMsg.id = d.user_message_id; if (d.user_message_id > lastSeenId.value) lastSeenId.value = d.user_message_id; }
            asst.runStatus = d.run_status || 'queued';

            if (d.run_status === 'failed') {
                // Dispatch-time failure (Redis down): the row was marked failed
                // server-side and carries no answer - show the error and drop the
                // empty placeholder.
                asst.streaming = false;
                error.value = d.error ?? 'The agent could not be reached. Please try again.';
                if (!asst.blocks.length) messages.value = messages.value.filter((m) => m !== asst);
            } else {
                asst.streaming = true;
                queued = true;
            }
        }
    } catch (e) {
        if (e?.name !== 'AbortError') error.value = 'Network error talking to the agent.';
        messages.value = messages.value.filter((m) => m !== asst);
    } finally {
        // The dispatch POST is done; the turn now lives on the queue. `busy` stays
        // true via asst.streaming until the tail settles the row.
        sending.value = false;
        controller = null;
        await scrollToBottom();
    }

    // Watch the queued turn produce (blocks stream in via the tail snapshots).
    if (queued) await attachTail(asst);
    else if (inflight) await attachTail(inflight);
}
/**
 * Detach this browser from the in-flight turn: abort the local SSE readers so a
 * navigated-away / unmounted page stops consuming the stream. Purely local — the
 * turn keeps producing (and persisting) server-side (ADR-0019). Safe on
 * navigation; it must NOT cancel the producer, so background (dispatch /
 * scheduled) turns you're only watching are never stopped by browsing away.
 */
function detach() {
    if (controller) controller.abort();
    for (const c of tails.values()) c.abort();
    tails.clear();
}
/**
 * Stop the in-flight turn (ENG-596): detach the local readers AND ask the
 * server to cancel the producer (laravel runtime; VM agents return 501 and
 * keep running server-side - the old detach-only behavior). Fires ONLY from the
 * composer's Stop button (@stop) — never on navigation/unmount, so clicking
 * through the first-plan / scheduled threads can't cancel their own running turns.
 */
async function stop() {
    detach();

    if (activeId.value) {
        try {
            await fetch(route('employees.chat.stop', props.employee.id), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', ...csrfHeaders(), 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ conversation_id: activeId.value }),
            });
        } catch { /* detach already happened; the reaper is the backstop */ }
    }

    // Every live turn, not just the last one: the server cancels the whole thread
    // (a producing turn plus anything queued behind it), so the UI must settle all
    // of them or a queued bubble keeps spinning after the user asked for silence.
    for (const m of messages.value) {
        if (m.role === 'assistant' && m.streaming) {
            m.streaming = false;
            m.runStatus = 'cancelled';
        }
    }
    sending.value = false;
}
function askSuggestion(prompt) { draft.value = prompt; send(); }

// ── Connectors / Slack setup (ENG-534) ──
function openConnectors() {
    router.visit(route('employees.integrations.index', props.employee.id));
}
const connectingSlack = ref(false);
function connectSlack() {
    if (connectingSlack.value) return;
    connectingSlack.value = true;
    // Mirrors Channels/Slack.vue: ask the server for the OAuth URL, then redirect.
    fetch(route('employees.integrations.redirect', { employee: props.employee.id, provider: 'slack' }), {
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
    })
        .then((r) => r.json())
        .then((data) => { if (data?.url) window.location.href = data.url; else connectingSlack.value = false; })
        .catch(() => { connectingSlack.value = false; });
}

// ── Prompt library / "Explore what Raya can do" poster ──
const categories = computed(() => props.capabilities || []);
const CONNECTOR_LOGOS = ['/images/tiktok.svg', '/images/shopify-bag.svg', '/images/google-sheets.svg', '/images/google-ads.svg', '/images/meta.svg'];

const activeCat = ref(categories.value[0]?.key ?? null);
const activeCategory = computed(() => categories.value.find((c) => c.key === activeCat.value) ?? categories.value[0] ?? null);
const landingPrompts = computed(() => (activeCategory.value?.prompts ?? []).slice(0, 4));

const libraryOpen = ref(false);
const libraryCat = ref(activeCat.value);
const librarySearch = ref('');
const libraryPrompts = computed(() => {
    const q = librarySearch.value.trim().toLowerCase();
    if (q) {
        return categories.value
            .flatMap((c) => (c.prompts ?? []).map((p) => ({ ...p, cat: c.key })))
            .filter((p) => p.title.toLowerCase().includes(q) || p.prompt.toLowerCase().includes(q));
    }
    const c = categories.value.find((x) => x.key === libraryCat.value) ?? categories.value[0] ?? null;
    return (c?.prompts ?? []).map((p) => ({ ...p, cat: c.key }));
});
function openLibrary(catKey) {
    libraryCat.value = catKey ?? activeCat.value;
    librarySearch.value = '';
    libraryOpen.value = true;
}
function pickPrompt(prompt) { libraryOpen.value = false; askSuggestion(prompt); }

// Live pre-fill: the first-run tour finishes ON this page (already mounted, so
// onMounted's takeChatPrefill won't re-run), so it stashes the example task and
// fires `chat:prefill` for us to pick up right now.
function onExternalPrefill() {
    if (props.suspended) return;
    const prefill = takeChatPrefill(props.employee.id);
    if (!prefill) return;
    draft.value = prefill.prompt;
    prefillContext.value = prefill.context || '';
    prefillLabel.value = prefill.label || '';
}

onMounted(() => {
    scrollToBottom(true);
    window.addEventListener('chat:prefill', onExternalPrefill);
    // Pre-fill hand-off (ENG-559): populate the composer and wait for the user
    // to send - distinct from `initialPrompt` (?prompt=…), which auto-sends.
    const prefill = takeChatPrefill(props.employee.id);
    if (props.initialPrompt && !props.suspended) {
        askSuggestion(props.initialPrompt);
    } else if (prefill && !props.suspended) {
        draft.value = prefill.prompt;
        prefillContext.value = prefill.context || '';
        prefillLabel.value = prefill.label || '';
        resumeIfStreaming();
    } else {
        resumeIfStreaming();
    }
    pollTimer = setInterval(pollOnce, 4000);
    // The draggable rail width only applies on the desktop (non-mobile) layout.
    railMq = window.matchMedia('(min-width: 768px)');
    isDesktop.value = railMq.matches;
    railMq.addEventListener('change', onRailMqChange);
    window.addEventListener('keydown', onRailArrowKey);
    document.addEventListener('click', onFilterDocClick);
});
onUnmounted(() => {
    if (pollTimer) clearInterval(pollTimer);
    dockRO?.disconnect();
    detach();
    window.removeEventListener('chat:prefill', onExternalPrefill);
    window.removeEventListener('keydown', onRailArrowKey);
    railMq?.removeEventListener('change', onRailMqChange);
    window.removeEventListener('mousemove', onRailResize);
    window.removeEventListener('mouseup', endRailResize);
    document.removeEventListener('click', onFilterDocClick);
});
</script>

<template>
    <Head :title="`Ask ${employee.name}`" />

    <AuthenticatedLayout>
        <div class="raya" @dragover.prevent="dragOver = true" @dragleave.prevent="dragOver = false" @drop="onDrop">
            <!-- Conversation rail (dark) - drag-resizable on desktop. -->
            <aside class="raya-rail" :style="isDesktop ? { width: railWidth + 'px' } : {}">
                <div class="raya-rail-head">
                    <span class="raya-rail-brand">{{ employee.name }}</span>
                </div>

                <button type="button" class="raya-newchat" @click="newChat">
                    <SquarePen class="h-[17px] w-[17px]" />
                    <span>New chat</span>
                </button>

                <div class="raya-rail-label">
                    <span>Chats</span>
                    <div class="raya-filter">
                        <button
                            ref="filterBtnRef"
                            type="button"
                            aria-label="Filter chats"
                            class="raya-filter-btn"
                            :class="{ 'raya-filter-btn--active': chatFilter !== 'direct' }"
                            @click="filterOpen = !filterOpen"
                        >
                            <SlidersHorizontal class="h-[15px] w-[15px]" />
                        </button>
                        <div v-if="filterOpen" ref="filterPanelRef" class="raya-filter-panel">
                            <button
                                v-for="o in CHAT_FILTER_OPTIONS"
                                :key="o.key"
                                type="button"
                                class="raya-filter-opt"
                                :class="{ 'raya-filter-opt--on': chatFilter === o.key }"
                                @click="setChatFilter(o.key)"
                            >
                                <Check v-if="chatFilter === o.key" class="h-[14px] w-[14px]" />
                                <span v-else class="raya-filter-opt-dot"></span>
                                <span>{{ o.label }}</span>
                            </button>
                        </div>
                    </div>
                </div>
                <ul class="raya-list">
                    <li v-for="c in visibleConversations" :key="c.id">
                        <div class="raya-item" :class="{ 'raya-item--active': c.id === activeId }" @click="selectConversation(c.id)">
                            <span class="raya-item-title">{{ c.title || 'New chat' }}</span>
                            <!-- Per-job scheduled-run thread (ENG-617). -->
                            <span v-if="c.source === 'scheduled'" class="raya-badge" title="Scheduled run">scheduled</span>
                        </div>
                    </li>
                    <li v-if="!visibleConversations.length" class="raya-empty">No chats yet.</li>
                </ul>
            </aside>

            <!-- Drag handle to resize the rail (desktop only). A real grabbable
                 strip with a hairline that thickens / tints on hover. -->
            <div class="raya-resizer" @mousedown.prevent="startRailResize" title="Drag to resize the sidebar">
                <div class="raya-resizer-line"></div>
            </div>

            <!-- Chat column (light) -->
            <section class="raya-main">
                <header v-if="messages.length" class="raya-header">
                    <img src="/images/mascot/avatar.png" alt="" class="raya-logo" />
                    <h1 class="raya-title">Ask {{ employee.name }}</h1>
                </header>

                <div v-if="dragOver && !suspended" class="raya-drop">
                    <span>Drop images or files to attach</span>
                </div>

                <div v-if="suspended" class="raya-banner raya-banner--warn">
                    <span>Your agent is paused - you’re out of credits.</span>
                    <Link :href="route('billing.index')" class="raya-banner-btn">Top up credits</Link>
                </div>

                <div ref="scroller" class="raya-scroll" :style="{ '--dock-h': dockHeight + 'px' }" @scroll.passive="onScroll">
                    <!-- ── Landing / empty state ── -->
                    <div v-if="!messages.length" class="raya-landing">
                        <div class="raya-hero">
                            <img src="/images/mascot/wave.png" alt="" class="raya-hero-logo" />
                            <h1 class="raya-hero-title">I'm your creative teammate 👋</h1>
                            <p class="raya-hero-sub">Give me tasks to make your creative process easier.</p>
                        </div>

                        <!-- Show the generic connectors pill directly. -->
                        <Link :href="route('employees.integrations.index', employee.id)" class="raya-connectors">
                            <span class="raya-connectors-icons">
                                <img v-for="(logo, i) in CONNECTOR_LOGOS" :key="i" :src="logo" alt="" />
                            </span>
                            <span class="raya-connectors-label">Add connectors to do more with {{ employee.name }}</span>
                        </Link>

                        <div v-if="canWrite" data-tour="chat-composer" class="raya-landing-composer">
                            <Composer
                                v-model="draft" :suspended="suspended" :sending="busy" :error="error"
                                :images="images" :docs="docs" :integrations="composerIntegrations" :autofocus="true"
                                :context-label="prefillLabel"
                                @send="send" @stop="stop" @paste="onPaste" @add-files="addFiles"
                                @remove-image="removeImage" @remove-doc="removeDoc" @open-connectors="openConnectors"
                                @clear-context="clearPrefillContext"
                            />
                        </div>

                        <!-- Explore what the agent can do -->
                        <div v-if="categories.length" class="raya-explore">
                            <h2 class="raya-explore-title">Explore what {{ employee.name }} can do</h2>

                            <div class="raya-tabs">
                                <button
                                    v-for="cat in categories" :key="cat.key" type="button"
                                    class="raya-tab" :class="{ 'raya-tab--active': cat.key === activeCat }"
                                    @click="activeCat = cat.key"
                                >
                                    <component :is="CATEGORY_ICONS[cat.icon]" class="raya-tab-icon h-4 w-4" />
                                    <span>{{ cat.label }}</span>
                                </button>
                                <button type="button" class="raya-tab raya-tab--search" aria-label="Search prompts" @click="openLibrary(activeCat)">
                                    <Search class="h-[18px] w-[18px]" />
                                </button>
                            </div>

                            <div class="raya-prompt-card">
                                <button
                                    v-for="(p, i) in landingPrompts" :key="i" type="button"
                                    class="raya-prompt-row" @click="askSuggestion(p.prompt)"
                                >
                                    <Sparkles class="raya-prompt-spark h-4 w-4" />
                                    <span class="raya-prompt-title">{{ p.title }}</span>
                                    <span class="raya-prompt-desc">{{ p.prompt }}</span>
                                    <ArrowUp class="raya-prompt-arrow h-4 w-4" />
                                </button>
                                <button type="button" class="raya-view-more" @click="openLibrary(activeCat)">View more</button>
                            </div>
                        </div>
                    </div>

                    <!-- ── Conversation thread ── -->
                    <div v-else class="raya-thread">
                        <div v-for="(m, i) in messages" :key="m.id ?? ('t' + i)" class="raya-turn">
                            <!-- User -->
                            <template v-if="m.role === 'user'">
                                <div class="raya-user-row">
                                    <div class="raya-user-bubble">
                                        <div v-if="m.images && m.images.length" class="raya-user-media">
                                            <img v-for="(src, k) in m.images" :key="k" :src="src" alt="attachment" />
                                        </div>
                                        <div v-if="m.docs && m.docs.length" class="raya-user-docs">
                                            <span v-for="(d, k) in m.docs" :key="k"><FileText class="h-3 w-3" />{{ d.name }}</span>
                                        </div>
                                        <div v-if="m.text" class="raya-user-text md" v-html="renderMarkdown(m.text)"></div>
                                    </div>
                                </div>
                                <div v-if="m.at" class="raya-user-time">{{ timeAgo(m.at) }}</div>
                            </template>

                            <!-- Assistant -->
                            <template v-else>
                                <div class="raya-asst-row">
                                    <!-- The mascot rides only the loader (a turn with no content yet);
                                         once the message has content it's hidden. (ENG-561) -->
                                    <img v-if="m.streaming && !m.blocks.length" src="/images/mascot/avatar.png" alt="" class="raya-asst-avatar" />
                                    <div class="raya-asst-body">
                                        <div v-if="m.streaming && !m.blocks.length" class="raya-pending">
                                            <span class="raya-dot" /><span class="raya-dot" /><span class="raya-dot" />
                                            <!-- The turn is queued behind another one in this thread, or
                                                 behind the agent's own busy work (ADR-0041 §C admission):
                                                 say so, distinct from the ordinary "thinking" loader. -->
                                            <span v-if="loaderLabel(i)" class="raya-pending-label">{{ loaderLabel(i) }}</span>
                                        </div>
                                        <AssistantBlocks v-else :blocks="m.blocks" :streaming="!!m.streaming" :employee="employee" />
                                        <!-- A turn that produced no answer at all - producer died mid-stream
                                             (ENG-592), reaped while still queued, or never enqueued: say
                                             which, and offer a one-click retry. -->
                                        <div v-if="undeliveredLabel(m.failedReason)" class="raya-interrupted">
                                            <span class="raya-interrupted-label">{{ undeliveredLabel(m.failedReason) }}</span>
                                            <button type="button" class="raya-interrupted-retry" :disabled="sending" @click="retryInterrupted(m)">Retry</button>
                                        </div>
                                        <!-- Keep the thread visibly alive while the agent works between
                                             outputs (tools, subagents) so it never looks like it stopped. ENG-530 -->
                                        <div v-if="m.streaming && m.blocks.length && m.blocks[m.blocks.length - 1].kind !== 'text'" class="raya-working">
                                            <img src="/images/mascot/avatar.png" alt="" class="raya-working-logo" />
                                            <span class="raya-dot" /><span class="raya-dot" /><span class="raya-dot" />
                                            <span class="raya-working-label">Working…</span>
                                        </div>

                                        <!-- Actions once the turn is settled: copy / like / dislike.
                                             Always shown on the last message; on older turns only
                                             while the turn is hovered. -->
                                        <div v-if="!m.streaming && m.blocks.length && assistantText(m)" class="raya-asst-actions" :class="{ 'raya-asst-actions--hover': i !== messages.length - 1 }">
                                            <button type="button" class="raya-act" :title="copiedId === (m.id ?? m) ? 'Copied' : 'Copy'" :aria-label="copiedId === (m.id ?? m) ? 'Copied' : 'Copy'" @click="copyMessage(m)">
                                                <component :is="copiedId === (m.id ?? m) ? Check : Copy" class="h-[17px] w-[17px]" />
                                            </button>
                                            <button type="button" class="raya-act" :class="{ 'raya-act--on': feedback[m.id] === 'positive' }" title="Good response" aria-label="Good response" @click="openFeedback(m, 'positive')">
                                                <ThumbsUp class="h-[17px] w-[17px]" />
                                            </button>
                                            <button type="button" class="raya-act" :class="{ 'raya-act--on': feedback[m.id] === 'negative' }" title="Bad response" aria-label="Bad response" @click="openFeedback(m, 'negative')">
                                                <ThumbsDown class="h-[17px] w-[17px]" />
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </template>
                        </div>

                        <!-- Reopened mid-run: the agent is still working this turn
                             server-side. Clears the moment the reconciler backfills
                             the answer (it arrives via poll as an assistant turn). -->
                        <div v-if="awaitingReply" class="raya-turn">
                            <div class="raya-asst-row">
                                <div class="raya-asst-body">
                                    <div class="raya-working">
                                        <img src="/images/mascot/avatar.png" alt="" class="raya-working-logo" />
                                        <span class="raya-dot" /><span class="raya-dot" /><span class="raya-dot" />
                                        <span class="raya-working-label">Working…</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Docked composer (only once a conversation has started) -->
                <div v-if="messages.length" ref="composerWrap" class="raya-composer-wrap">
                    <!-- Goal + todos docked directly above the chat input (ENG-547). -->
                    <GoalHeader v-if="goalState" :goal-state="goalState" />
                    <!-- Tour anchor mirrors the landing composer's: the final tour step
                         spotlights [data-tour="chat-composer"], and only one composer is
                         ever mounted (landing vs docked), so both carry the marker. -->
                    <Composer
                        v-if="canWrite"
                        data-tour="chat-composer"
                        v-model="draft" :suspended="suspended" :sending="busy" :error="error"
                        :images="images" :docs="docs" :integrations="composerIntegrations"
                        :context-label="prefillLabel"
                        @send="send" @stop="stop" @paste="onPaste" @add-files="addFiles"
                        @remove-image="removeImage" @remove-doc="removeDoc" @open-connectors="openConnectors"
                        @clear-context="clearPrefillContext"
                    />
                    <div v-else class="raya-readonly">
                        This is a background task your agent ran on its own · read-only
                    </div>
                </div>
            </section>
        </div>

        <!-- ── Prompt Library modal ── -->
        <Teleport to="body">
            <div v-if="libraryOpen" class="raya-modal-overlay" @click.self="libraryOpen = false">
                <div class="raya-modal" role="dialog" aria-modal="true" aria-label="Prompt Library">
                    <div class="raya-modal-head">
                        <h2 class="raya-modal-title">Prompt Library</h2>
                        <button type="button" class="raya-modal-close" aria-label="Close" @click="libraryOpen = false">
                            <X class="h-5 w-5" />
                        </button>
                    </div>

                    <div class="raya-modal-search">
                        <Search class="h-[18px] w-[18px]" />
                        <input v-model="librarySearch" type="text" placeholder="Search keywords" />
                    </div>

                    <div class="raya-modal-body">
                        <div class="raya-modal-cats">
                            <button
                                v-for="cat in categories" :key="cat.key" type="button"
                                class="raya-modal-cat" :class="{ 'raya-modal-cat--active': !librarySearch && cat.key === libraryCat }"
                                @click="librarySearch = ''; libraryCat = cat.key"
                            >
                                <component :is="CATEGORY_ICONS[cat.icon]" class="h-[18px] w-[18px]" />
                                <span>{{ cat.label }}</span>
                            </button>
                        </div>

                        <div class="raya-modal-prompts">
                            <button
                                v-for="(p, i) in libraryPrompts" :key="i" type="button"
                                class="raya-prompt-row raya-prompt-row--stack" @click="pickPrompt(p.prompt)"
                            >
                                <Sparkles class="raya-prompt-spark h-[18px] w-[18px]" />
                                <div class="raya-prompt-copy">
                                    <span class="raya-prompt-title">{{ p.title }}</span>
                                    <span class="raya-prompt-desc">{{ p.prompt }}</span>
                                </div>
                                <ArrowUp class="raya-prompt-arrow h-[18px] w-[18px]" />
                            </button>
                            <p v-if="!libraryPrompts.length" class="raya-modal-empty">No prompts match “{{ librarySearch }}”.</p>
                        </div>
                    </div>
                </div>
            </div>
        </Teleport>

        <!-- Feedback modal (opened by the thumbs up/down actions). -->
        <Teleport to="body">
            <div v-if="fb.open" class="raya-modal-overlay" @click.self="closeFeedback">
                <div class="raya-fb" role="dialog" aria-modal="true" :aria-label="fb.sentiment === 'negative' ? 'Give negative feedback' : 'Give positive feedback'">
                    <h2 class="raya-fb-title">{{ fb.sentiment === 'negative' ? 'Give negative feedback' : 'Give positive feedback' }}</h2>

                    <template v-if="fb.sentiment === 'negative'">
                        <label class="raya-fb-label" for="raya-fb-issue">What type of issue do you wish to report? (optional)</label>
                        <div class="raya-fb-select">
                            <select id="raya-fb-issue" v-model="fb.issueType">
                                <option value="">Select…</option>
                                <option v-for="opt in FEEDBACK_ISSUES" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
                            </select>
                            <ChevronDown class="raya-fb-select-icon h-[18px] w-[18px]" />
                        </div>
                    </template>

                    <label class="raya-fb-label" for="raya-fb-details">Please provide details: (optional)</label>
                    <textarea
                        id="raya-fb-details"
                        v-model="fb.details"
                        class="raya-fb-textarea"
                        :placeholder="fb.sentiment === 'negative' ? 'What was unsatisfying about this response?' : 'What was satisfying about this response?'"
                    ></textarea>

                    <div class="raya-fb-actions">
                        <button type="button" class="raya-fb-btn raya-fb-btn--ghost" @click="closeFeedback">Cancel</button>
                        <button type="button" class="raya-fb-btn raya-fb-btn--solid" :disabled="fb.saving" @click="submitFeedback">Submit</button>
                    </div>
                </div>
            </div>
        </Teleport>
    </AuthenticatedLayout>
</template>

<style scoped>
/* Full-bleed chat that overrides the app's brutalist shell for this page. It
   fills the layout's <main>, which already offsets for the app nav rail (in
   both its collapsed 64px and expanded 270px states), so the chat sits flush
   beside it without overlap. */
.raya {
    height: 100dvh;
    width: 100%;
    display: flex;
    overflow: hidden;
    background: #f7f7f7;
    font-family: 'Inter', system-ui, sans-serif;
    color: #1a1a1a;
}

/* ── Dark conversation rail ── */
.raya-rail {
    width: 236px;
    flex-shrink: 0;
    display: flex;
    flex-direction: column;
    padding: 14px 12px;
    color: #ededed;
    background: #17181c;
    border-right: 1px solid rgba(255, 255, 255, 0.08);
    overflow: hidden;
}
.raya-rail--closed { width: 62px; align-items: center; }
.raya-rail-head { display: flex; align-items: center; justify-content: space-between; padding: 2px 6px 20px; }
.raya-rail--closed .raya-rail-head { justify-content: center; padding: 2px 0 10px; }
.raya-rail-brand { font-size: 15px; font-weight: 700; letter-spacing: -0.01em; color: #fff; }
.raya-icon-btn { display: inline-flex; padding: 6px; border-radius: 8px; color: rgba(255, 255, 255, 0.55); background: none; border: 0; cursor: pointer; }
.raya-icon-btn:hover { color: #fff; background: rgba(255, 255, 255, 0.08); }

.raya-newchat {
    display: flex; align-items: center; gap: 10px;
    width: 100%; padding: 8px 10px; margin-bottom: 18px;
    font-size: 14px; font-weight: 700; color: #ec4899;
    background: none; border: 0; border-radius: 10px; cursor: pointer; text-align: left;
}
.raya-rail--closed .raya-newchat { justify-content: center; padding: 9px 0; }
.raya-newchat:hover { background: rgba(236, 72, 153, 0.14); color: #ec4899; }

.raya-current {
    margin: 4px 2px 10px;
    padding: 12px 12px;
    min-height: 58px;
    border: 1px solid rgba(255, 255, 255, 0.12);
    border-radius: 12px;
    background: rgba(255, 255, 255, 0.03);
    display: flex; align-items: flex-start;
}
.raya-current-title { font-size: 13px; line-height: 1.4; color: rgba(255, 255, 255, 0.82); display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }

.raya-rail-label { display: flex; align-items: center; justify-content: space-between; gap: 6px; padding: 6px 8px; font-size: 12px; color: rgba(255, 255, 255, 0.42); }

/* ── Chats filter (opposite side of the "Chats" label) ── */
.raya-filter { position: relative; }
.raya-filter-btn {
    display: inline-flex; align-items: center; justify-content: center;
    width: 26px; height: 26px; border-radius: 8px;
    color: rgba(255, 255, 255, 0.5); background: none; border: 0; cursor: pointer;
    transition: color 0.12s, background 0.12s;
}
.raya-filter-btn:hover { color: #fff; background: rgba(255, 255, 255, 0.08); }
.raya-filter-btn--active { color: #ec4899; }
.raya-filter-panel {
    position: absolute; top: calc(100% + 6px); right: 0; z-index: 60;
    min-width: 150px; padding: 5px;
    background: #202127; border: 1px solid rgba(255, 255, 255, 0.12);
    border-radius: 12px; box-shadow: 0 12px 30px rgba(0, 0, 0, 0.45);
}
.raya-filter-opt {
    display: flex; align-items: center; gap: 8px; width: 100%;
    padding: 7px 9px; border-radius: 8px;
    font-size: 13px; color: rgba(255, 255, 255, 0.72);
    background: none; border: 0; cursor: pointer; text-align: left;
}
.raya-filter-opt:hover { background: rgba(255, 255, 255, 0.07); color: #fff; }
.raya-filter-opt--on { color: #fff; }
.raya-filter-opt--on :deep(svg), .raya-filter-opt :deep(svg) { color: #ec4899; flex-shrink: 0; }
.raya-filter-opt-dot { width: 14px; height: 14px; flex-shrink: 0; }
.raya-list { list-style: none; margin: 0; padding: 0; flex: 1; overflow-y: auto; }
.raya-item {
    display: flex; align-items: center; gap: 6px;
    padding: 7px 10px; border-radius: 10px; cursor: pointer;
    font-size: 13px; color: rgba(255, 255, 255, 0.62);
}
.raya-item:hover { background: rgba(255, 255, 255, 0.06); color: rgba(255, 255, 255, 0.9); }
.raya-item--active { background: #ec4899; color: #fff; }
.raya-item--active:hover { background: #ec4899; color: #fff; }
.raya-item-title { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.raya-badge {
    flex-shrink: 0; font-size: 10px; line-height: 1; letter-spacing: 0.02em;
    text-transform: uppercase; padding: 3px 6px; border-radius: 999px;
    background: rgba(255, 255, 255, 0.12); color: rgba(255, 255, 255, 0.78);
}
.raya-item--active .raya-badge { background: rgba(255, 255, 255, 0.28); color: #fff; }
.raya-item-del { opacity: 0; color: rgba(255, 255, 255, 0.55); background: none; border: 0; cursor: pointer; display: inline-flex; padding: 2px; flex-shrink: 0; }
.raya-item:hover .raya-item-del { opacity: 1; }
.raya-item-del:hover { color: #fff; }
.raya-empty { padding: 8px 10px; font-size: 13px; color: rgba(255, 255, 255, 0.35); }

/* ── Rail resize handle ── */
.raya-resizer {
    flex-shrink: 0;
    width: 8px;
    margin-left: -4px;
    z-index: 5;
    display: flex;
    align-items: stretch;
    justify-content: center;
    cursor: col-resize;
}
.raya-resizer-line {
    width: 1px;
    background: rgba(255, 255, 255, 0.08);
    transition: width 0.12s ease, background 0.12s ease;
}
.raya-resizer:hover .raya-resizer-line { width: 3px; background: #ec4899; }

/* ── Light chat column ── */
.raya-main { flex: 1; min-width: 0; display: flex; flex-direction: column; position: relative; background: #f7f7f7; }
.raya-header {
    display: flex; align-items: center; gap: 12px;
    padding: 12px 24px; flex-shrink: 0;
    border-bottom: 1px solid #ececec;
    background: #f7f7f7;
}
.raya-logo { height: 26px; width: 26px; border-radius: 8px; object-fit: cover; }
.raya-title { font-size: 17px; font-weight: 700; letter-spacing: -0.015em; color: #1a1a1a; }

.raya-drop {
    position: absolute; inset: 0; z-index: 30; display: flex; align-items: center; justify-content: center;
    background: rgba(247, 247, 247, 0.9); border: 2px dashed #c9c9c9; pointer-events: none; font-size: 14px; color: #6f6f6f;
}
.raya-banner { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 10px 28px; font-size: 13px; background: #f2f6ff; color: #334; border-bottom: 1px solid #e6ecf5; }
.raya-banner--warn { background: #fff5f5; color: #7a2e2e; border-bottom-color: #f4dede; }
.raya-banner-btn { flex-shrink: 0; padding: 6px 12px; border-radius: 8px; background: #1a1a1a; color: #fff; font-size: 12px; font-weight: 600; text-decoration: none; }

.raya-scroll { flex: 1; overflow-y: auto; scroll-behavior: smooth; }
/* Bottom clearance tracks the docked overlay's live height (--dock-h, measured
   in JS): the composer alone when there's no goal, or composer + expanded
   goal+todo card. +24px gap keeps the last turn clear of the dock's top edge,
   so a message is never hidden behind it. Falls back to a static guess before
   the first measurement / if --dock-h is unset. */
.raya-thread { max-width: 720px; margin: 0 auto; padding: 24px 24px calc(var(--dock-h, 160px) + 24px); display: flex; flex-direction: column; gap: 22px; }

.raya-turn { display: flex; flex-direction: column; }

/* User */
.raya-user-row { display: flex; justify-content: flex-end; }
.raya-user-bubble {
    max-width: 82%;
    background: #ececec;
    color: #1a1a1a;
    padding: 11px 16px;
    border-radius: 18px;
    font-size: 14.5px;
    line-height: 1.5;
}
/* User bubble markdown - mirrors the assistant .md styling, tuned for the
   grey bubble (inherits its font-size/line-height/colour). */
.raya-user-text :deep(p) { margin: 0 0 0.6rem; }
.raya-user-text :deep(p:last-child) { margin-bottom: 0; }
.raya-user-text :deep(ul), .raya-user-text :deep(ol) { margin: 0 0 0.6rem; padding-left: 1.4rem; }
.raya-user-text :deep(ul) { list-style: disc; }
.raya-user-text :deep(ol) { list-style: decimal; }
.raya-user-text :deep(li) { margin: 0.2rem 0; }
.raya-user-text :deep(li:last-child) { margin-bottom: 0; }
.raya-user-text :deep(a) { color: #2563eb; text-decoration: underline; word-break: break-word; }
.raya-user-text :deep(strong) { font-weight: 700; }
.raya-user-text :deep(em) { font-style: italic; }
.raya-user-text :deep(code) { font-family: ui-monospace, 'SF Mono', 'JetBrains Mono', monospace; font-size: 0.86em; background: rgba(0, 0, 0, 0.06); padding: 0.12em 0.38em; border-radius: 5px; }
.raya-user-text :deep(pre) { background: #1c1c1e; color: #f5f5f5; padding: 0.7rem 0.9rem; border-radius: 10px; overflow-x: auto; margin: 0 0 0.6rem; }
.raya-user-text :deep(pre code) { background: none; padding: 0; color: inherit; font-size: 0.84em; }
.raya-user-text :deep(pre:last-child) { margin-bottom: 0; }
.raya-user-text :deep(h1), .raya-user-text :deep(h2), .raya-user-text :deep(h3) { font-weight: 700; margin: 0.8rem 0 0.4rem; line-height: 1.3; }
.raya-user-text :deep(h1:first-child), .raya-user-text :deep(h2:first-child), .raya-user-text :deep(h3:first-child) { margin-top: 0; }
.raya-user-text :deep(h1) { font-size: 1.3em; }
.raya-user-text :deep(h2) { font-size: 1.18em; }
.raya-user-text :deep(h3) { font-size: 1.05em; }
.raya-user-text :deep(blockquote) { border-left: 3px solid rgba(0, 0, 0, 0.18); padding-left: 0.8rem; margin: 0 0 0.6rem; color: #555; }
.raya-user-text :deep(hr) { border: none; border-top: 1px solid rgba(0, 0, 0, 0.12); margin: 0.8rem 0; }
.raya-user-text :deep(img) { max-width: 100%; height: auto; border-radius: 8px; }
.raya-user-text :deep(table) { border-collapse: collapse; margin: 0.3rem 0 0.6rem; font-size: 0.95em; }
.raya-user-text :deep(th), .raya-user-text :deep(td) { border: 1px solid rgba(0, 0, 0, 0.12); padding: 5px 9px; text-align: left; }
.raya-user-text :deep(th) { font-weight: 600; background: rgba(0, 0, 0, 0.04); }
.raya-user-media { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 8px; }
.raya-user-media img { max-height: 160px; max-width: 220px; border-radius: 12px; object-fit: cover; }
.raya-user-docs { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 8px; }
.raya-user-docs span { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; background: rgba(0, 0, 0, 0.06); padding: 4px 9px; border-radius: 8px; }
.raya-user-time { align-self: flex-end; margin-top: 6px; font-size: 12px; color: #9a9a9a; }

/* Assistant turn: mascot avatar beside the message (ENG-528) */
.raya-asst-row { display: flex; align-items: flex-start; gap: 12px; }
.raya-asst-avatar { height: 28px; width: 28px; border-radius: 8px; object-fit: cover; flex-shrink: 0; margin-top: 1px; }
.raya-asst-body { flex: 1; min-width: 0; }

/* Persistent "working" indicator while the agent is between outputs (ENG-530) */
.raya-working { display: flex; align-items: center; gap: 8px; margin-top: 10px; }
.raya-working-logo { height: 18px; width: 18px; border-radius: 5px; object-fit: cover; margin-right: 2px; }
.raya-working-label { font-size: 13px; color: #9a9a9a; }

/* ── Interrupted turn (reaper-settled, ENG-592) ── */
.raya-interrupted { display: flex; align-items: center; gap: 10px; margin-top: 8px; }
.raya-interrupted-label { font-size: 13px; color: #b3541e; }
.raya-interrupted-retry {
    padding: 4px 12px; border-radius: 8px; border: 1px solid #e3e3e3; background: none;
    font-size: 13px; cursor: pointer; color: #444; transition: background 0.12s ease;
}
.raya-interrupted-retry:hover:enabled { background: #f5f5f5; }
.raya-interrupted-retry:disabled { opacity: 0.5; cursor: default; }

/* ── Assistant message actions (copy / like / dislike) ── */
.raya-asst-actions { display: flex; align-items: center; gap: 2px; margin-top: 8px; }
/* On older turns the actions stay hidden until the turn is hovered (keyboard
   focus within also reveals them so they remain reachable). */
.raya-asst-actions--hover { opacity: 0; transition: opacity 0.12s ease; }
.raya-turn:hover .raya-asst-actions--hover,
.raya-turn:focus-within .raya-asst-actions--hover { opacity: 1; }
.raya-act {
    display: inline-flex; align-items: center; justify-content: center;
    padding: 6px; border-radius: 8px; border: 0; background: none; cursor: pointer;
    color: #9a9a9a; transition: color 0.12s ease, background 0.12s ease;
}
.raya-act:hover { color: #4a4a4a; background: rgba(0, 0, 0, 0.05); }
.raya-act--on { color: #ec4899; }
.raya-act--on:hover { color: #ec4899; }

/* ── Feedback modal ── */
.raya-fb {
    display: flex; flex-direction: column;
    width: 100%; max-width: 560px;
    padding: 26px 28px 22px;
    background: #fff; border-radius: 18px;
    box-shadow: 0 24px 70px rgba(0, 0, 0, 0.3);
}
.raya-fb-title { font-size: 22px; font-weight: 600; letter-spacing: -0.01em; color: #1a1a1a; margin-bottom: 16px; }
.raya-fb-label { display: block; font-size: 15px; font-weight: 400; color: #4a4a4a; margin-bottom: 8px; }
.raya-fb-select { position: relative; margin-bottom: 20px; }
.raya-fb-select select {
    appearance: none; -webkit-appearance: none;
    width: 100%; padding: 12px 40px 12px 14px;
    font-family: inherit; font-size: 15px; color: #1a1a1a;
    background: #fff; border: 1px solid #e0e0e0; border-radius: 12px; cursor: pointer;
}
.raya-fb-select select:focus { outline: none; border-color: #a5a5a5; }
.raya-fb-select-icon { position: absolute; right: 14px; top: 50%; transform: translateY(-50%); color: #6b7280; pointer-events: none; }
.raya-fb-textarea {
    width: 100%; min-height: 108px; resize: vertical;
    padding: 12px 14px; margin-bottom: 8px;
    font-family: inherit; font-size: 15px; color: #1a1a1a;
    background: #fff; border: 1px solid #e0e0e0; border-radius: 12px;
}
.raya-fb-textarea::placeholder { color: #9ca3af; }
.raya-fb-textarea:focus { outline: none; border-color: #2563eb; box-shadow: 0 0 0 1px #2563eb; }
.raya-fb-actions { display: flex; justify-content: flex-end; gap: 12px; margin-top: 12px; }
.raya-fb-btn { padding: 11px 22px; font-size: 15px; font-weight: 700; border-radius: 12px; cursor: pointer; border: 1px solid transparent; }
.raya-fb-btn--ghost { color: #1a1a1a; background: #fff; border-color: #e0e0e0; }
.raya-fb-btn--ghost:hover { background: #f5f5f5; }
.raya-fb-btn--solid { color: #fff; background: #111; }
.raya-fb-btn--solid:hover { background: #000; }
.raya-fb-btn--solid:disabled { opacity: 0.55; cursor: default; }

/* Assistant pending dots */
.raya-pending { display: flex; align-items: center; gap: 5px; padding: 4px 0; }
.raya-pending-label { margin-left: 6px; font-size: 13px; color: #9a9a9a; }
.raya-dot { width: 7px; height: 7px; border-radius: 50%; background: #c4c4c4; animation: raya-bounce 1.2s ease-in-out infinite; }
.raya-dot:nth-child(2) { animation-delay: 0.15s; }
.raya-dot:nth-child(3) { animation-delay: 0.3s; }
@keyframes raya-bounce { 0%, 60%, 100% { transform: translateY(0); opacity: 0.4; } 30% { transform: translateY(-4px); opacity: 1; } }

/* ── Landing / empty state ── */
.raya-landing { max-width: 680px; min-height: 100%; margin: 0 auto; padding: 40px 24px 72px; display: flex; flex-direction: column; align-items: center; justify-content: center; }
.raya-hero { display: flex; flex-direction: column; align-items: center; text-align: center; }
.raya-hero-logo { height: 64px; width: 64px; object-fit: contain; }
.raya-hero-title { margin-top: 10px; font-size: 27px; font-weight: 800; letter-spacing: -0.02em; color: #1a1a1a; }
.raya-hero-sub { margin-top: 8px; font-size: 14px; font-style: italic; color: #7c7c7c; }

/* Connectors pill */
.raya-connectors {
    display: inline-flex; align-items: center; gap: 12px;
    margin-top: 20px; padding: 8px 18px 8px 12px;
    background: #fff; border: 1px solid #ececec; border-radius: 999px;
    box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04); text-decoration: none;
    transition: border-color 0.15s, box-shadow 0.15s;
}
.raya-connectors:hover { border-color: #dcdcdc; box-shadow: 0 4px 14px rgba(0, 0, 0, 0.07); }
.raya-connectors-icons { display: inline-flex; align-items: center; }
.raya-connectors-icons img { height: 22px; width: 22px; padding: 3px; border-radius: 999px; background: #fff; border: 1px solid #efefef; object-fit: contain; margin-left: -8px; }
.raya-connectors-icons img:first-child { margin-left: 0; }
.raya-connectors-label { font-size: 13px; font-weight: 700; color: #1a1a1a; }
/* Slack setup CTA variant (button, one-click OAuth). ENG-534 */
.raya-connectors--slack { cursor: pointer; font-family: inherit; }
.raya-connectors--slack:disabled { opacity: 0.6; cursor: default; }
.raya-connectors--slack .raya-connectors-icons img { height: 22px; width: 22px; padding: 3px; border-radius: 999px; background: #fff; border: 1px solid #efefef; object-fit: contain; }

.raya-landing-composer { position: relative; z-index: 0; width: 100%; max-width: 640px; margin-top: 20px; }
/* Colorful prism glow peeking out beneath the composer (new-chat only). */
.raya-landing-composer::after {
    content: ''; position: absolute; left: 6%; right: 6%; bottom: -7px; height: 22px; z-index: -1;
    border-radius: 999px; filter: blur(9px); opacity: 0.55;
    background: linear-gradient(90deg, #f6b8a8 0%, #f7c9a0 18%, #f5e3a0 38%, #b9e6a8 58%, #a3ddd6 76%, #a9c8f0 100%);
}

/* Explore poster */
.raya-explore { width: 100%; max-width: 640px; margin-top: 40px; }
.raya-explore-title { font-size: 14px; font-weight: 700; color: #1a1a1a; margin-bottom: 12px; }
.raya-tabs { display: flex; gap: 8px; overflow-x: auto; padding-bottom: 4px; }
.raya-tab {
    display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 6px;
    flex: 1 0 auto; min-width: 80px; padding: 10px 8px;
    background: #fff; border: 1px solid #ececec; border-radius: 11px; cursor: pointer;
    font-size: 12.5px; font-weight: 600; color: #1a1a1a; transition: border-color 0.15s, background 0.15s;
}
.raya-tab:hover { border-color: #dcdcdc; }
.raya-tab-icon { color: #ec4899; }
.raya-tab--active { border-color: #f9a8d4; background: #fdf2f8; }
.raya-tab--search { flex: 0 0 auto; min-width: 52px; color: #6f6f6f; }

.raya-prompt-card { margin-top: 12px; background: #fff; border: 1px solid #ececec; border-radius: 14px; padding: 5px 5px 0; }
.raya-prompt-row {
    display: flex; align-items: center; gap: 12px; width: 100%;
    padding: 12px 14px; background: none; border: 0; cursor: pointer; text-align: left; border-radius: 10px;
}
.raya-prompt-row:hover { background: #fafafa; }
.raya-prompt-spark { flex-shrink: 0; color: #ec4899; }
.raya-prompt-title { flex-shrink: 0; font-size: 13.5px; font-weight: 700; color: #1a1a1a; }
.raya-prompt-desc { flex: 1; min-width: 0; font-size: 13.5px; color: #9a9a9a; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.raya-prompt-row:not(.raya-prompt-row--stack) .raya-prompt-desc::before { content: '– '; }
.raya-prompt-arrow { flex-shrink: 0; color: #bdbdbd; }
.raya-prompt-row:hover .raya-prompt-arrow { color: #6f6f6f; }
.raya-view-more {
    display: block; width: 100%; padding: 12px; margin-top: 4px;
    border: 0; border-top: 1px solid #f0f0f0; background: none; cursor: pointer;
    font-size: 13.5px; font-weight: 600; color: #4a4a4a;
}
.raya-view-more:hover { color: #1a1a1a; }

/* ── Prompt Library modal ── */
.raya-modal-overlay { position: fixed; inset: 0; z-index: 100; display: flex; align-items: center; justify-content: center; padding: 24px; background: rgba(30, 30, 30, 0.55); }
.raya-modal { display: flex; flex-direction: column; width: 100%; max-width: 720px; max-height: 82vh; background: #fff; border-radius: 18px; box-shadow: 0 24px 70px rgba(0, 0, 0, 0.3); overflow: hidden; }
.raya-modal-head { display: flex; align-items: center; justify-content: space-between; padding: 18px 22px 4px; }
.raya-modal-title { font-size: 19px; font-weight: 800; letter-spacing: -0.01em; color: #1a1a1a; }
.raya-modal-close { display: inline-flex; padding: 6px; border-radius: 8px; color: #9a9a9a; background: none; border: 0; cursor: pointer; }
.raya-modal-close:hover { color: #1a1a1a; background: #f2f2f2; }
.raya-modal-search { display: flex; align-items: center; gap: 10px; margin: 12px 22px 8px; padding: 10px 14px; border: 1px solid #e6e6e6; border-radius: 11px; color: #9a9a9a; }
.raya-modal-search input { flex: 1; border: 0; outline: none; background: transparent; font-family: inherit; font-size: 14px; color: #1a1a1a; }
.raya-modal-search input::placeholder { color: #b0b0b0; }
.raya-modal-search input:focus, .raya-modal-search input:focus-visible { box-shadow: none; outline: none; }
.raya-modal-body { display: flex; gap: 8px; flex: 1; min-height: 0; padding: 8px 18px 20px; }
.raya-modal-cats { flex: 0 0 180px; display: flex; flex-direction: column; gap: 2px; padding-right: 12px; border-right: 1px solid #f0f0f0; overflow-y: auto; }
.raya-modal-cat { display: flex; align-items: center; gap: 10px; padding: 10px 12px; background: none; border: 0; border-radius: 10px; cursor: pointer; font-size: 14px; font-weight: 600; color: #3a3a3a; text-align: left; }
.raya-modal-cat svg { color: #ec4899; flex-shrink: 0; }
.raya-modal-cat:hover { background: #f6f6f6; }
.raya-modal-cat--active { background: #fdf2f8; color: #1a1a1a; }
.raya-modal-prompts { flex: 1; min-width: 0; overflow-y: auto; padding: 0 6px 0 12px; }
.raya-prompt-row--stack { align-items: flex-start; padding: 14px 8px; }
.raya-prompt-copy { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 3px; }
.raya-prompt-row--stack .raya-prompt-title { font-size: 14px; }
.raya-prompt-row--stack .raya-prompt-desc { white-space: normal; }
.raya-prompt-row--stack .raya-prompt-spark { margin-top: 2px; }
.raya-prompt-row--stack .raya-prompt-arrow { margin-top: 4px; }
.raya-modal-empty { padding: 24px 8px; font-size: 15px; color: #9a9a9a; }

/* ── Docked composer (active conversation) ── */
.raya-composer-wrap {
    position: absolute; left: 0; right: 0; bottom: 0;
    padding: 0 24px 22px;
    background: linear-gradient(to top, #f7f7f7 62%, rgba(247, 247, 247, 0));
    pointer-events: none;
}
.raya-composer-wrap > * { max-width: 720px; margin: 0 auto; pointer-events: auto; }
.raya-readonly { padding: 14px 18px; text-align: center; font-size: 13px; color: #9a9a9a; }

@media (max-width: 767px) {
    .raya-rail { display: none; }
    .raya-resizer { display: none; }
    .raya-thread { padding: 20px 16px calc(var(--dock-h, 170px) + 20px); }
    .raya-landing { padding: 28px 16px 60px; }
    .raya-hero-title { font-size: 23px; }
    .raya-modal-body { flex-direction: column; }
    .raya-modal-cats { flex: 0 0 auto; flex-direction: row; overflow-x: auto; border-right: 0; border-bottom: 1px solid #f0f0f0; padding: 0 0 10px; }
    .raya-modal-cat span { display: none; }
}

</style>
