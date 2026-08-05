<!--
  Renders one assistant turn as an ordered timeline of blocks:
    · thinking  - collapsible "Thinking Complete" reasoning (open while it streams)
    · tool      - a tool call (friendly title + status) with its result entities
    · text      - narration / the final synthesized answer, rendered as markdown

  The shape mirrors the server-side reducer in EmployeeChatController so a
  reloaded turn looks identical to the one that just streamed.
-->
<script setup>
import { computed, reactive } from 'vue';
import { marked } from 'marked';
import DOMPurify from 'dompurify';
import { ChevronRight, CheckCircle2, Loader2, CircleAlert, Download } from 'lucide-vue-next';

const { openAsset } = useAssetModal();

const props = defineProps({
    blocks: { type: Array, default: () => [] },
    streaming: { type: Boolean, default: false },
    employee: { type: Object, default: null },
});

marked.setOptions({ gfm: true, breaks: true });
DOMPurify.addHook('afterSanitizeAttributes', (node) => {
    if (node.tagName === 'A') { node.setAttribute('target', '_blank'); node.setAttribute('rel', 'noopener noreferrer'); }
});
// Best-effort inline images (ENG-556): the agent pastes a bare image URL and
// Slack unfurls it, but marked turns a bare URL into a plain <a> autolink, so
// our chat showed a link, not the picture. After sanitizing, promote autolinked
// image URLs (an <a> whose visible text IS its href) to <img>. Markdown image
// syntax `![](url)` already renders as <img> and is untouched; a titled link
// `[see](url.png)` keeps its text, so it stays a link. http(s) only.
const IMAGE_URL_RE = /^https?:\/\/\S+?(\.(?:png|jpe?g|webp|gif|avif)(?:\?\S*)?|fal\.media\/\S*)$/i;
const isImageUrl = (u) => {
    const s = String(u ?? '');
    return /^https?:\/\//i.test(s) && (IMAGE_URL_RE.test(s) || /:\/\/[^/]*fal\.media\//i.test(s));
};
const linkifyImages = (html) => html.replace(
    /<a\b[^>]*href="([^"]+)"[^>]*>([\s\S]*?)<\/a>/gi,
    (match, href, inner) => {
        const text = inner.replace(/<[^>]+>/g, '').trim();
        if (isImageUrl(href) && (text === '' || text === href)) {
            return `<img src="${href}" alt="" loading="lazy">`;
        }
        return match;
    },
);
// Group a carousel the agent emitted as repeated "Slide N" + image into a
// compact side-by-side gallery, instead of full-width stacked images. Only fires
// with ≥2 standalone images; otherwise the HTML is returned untouched. (ENG-561)
function groupSlideGallery(html) {
    if (typeof window === 'undefined' || (html.match(/<img/gi) || []).length < 2) return html;
    const doc = new DOMParser().parseFromString(`<body>${html}</body>`, 'text/html');
    const isEl = (n) => n.nodeType === 1;
    const isImgPara = (n) => isEl(n) && n.tagName === 'P' && n.querySelector('img') && n.textContent.trim() === '';
    const isSlideLabel = (n) => isEl(n) && /^(P|H[1-6])$/.test(n.tagName) && /^slide\b/i.test(n.textContent.trim());
    const out = [];
    let buf = [];
    let label = null;
    const flush = () => {
        if (buf.length >= 2) {
            const g = doc.createElement('div');
            g.className = 'md-gallery';
            for (const it of buf) {
                const img = it.para.querySelector('img');
                const a = doc.createElement('a');
                a.className = 'md-slide';
                a.setAttribute('href', img.getAttribute('src') || '');
                a.setAttribute('target', '_blank');
                a.setAttribute('rel', 'noopener noreferrer');
                a.appendChild(img);
                if (it.label) {
                    const cap = doc.createElement('span');
                    cap.className = 'md-slide-cap';
                    cap.textContent = it.label.textContent.trim();
                    a.appendChild(cap);
                }
                g.appendChild(a);
            }
            out.push(g);
        } else {
            for (const it of buf) { if (it.label) out.push(it.label); out.push(it.para); }
        }
        buf = [];
    };
    for (const n of Array.from(doc.body.childNodes)) {
        // marked emits "\n" text nodes between blocks - ignore them so a
        // label→image run stays contiguous (they carry no visual weight).
        if (n.nodeType === 3 && n.textContent.trim() === '') continue;
        if (isSlideLabel(n)) { if (label) out.push(label); label = n; continue; }
        if (isImgPara(n)) { buf.push({ label, para: n }); label = null; continue; }
        if (label) { out.push(label); label = null; }
        flush();
        out.push(n);
    }
    if (label) out.push(label);
    flush();
    const wrap = doc.createElement('div');
    for (const n of out) wrap.appendChild(n);
    return wrap.innerHTML;
}
// Make generated-asset images (fal.media) in the answer clickable - each one
// opens the app-wide asset modal (image + 3 CTAs) in place, rather than
// navigating away. We only have the image URL here, so the link carries it in
// `data-asset-url`; a delegated click handler (onAssetClick) reads it and opens
// the modal. `href` stays the raw image so middle-click / open-in-new-tab still
// works. Runs on both standalone images and carousel slides. (ENG-562)
function linkAssetImages(html) {
    if (typeof window === 'undefined' || !props.employee?.id || !/fal\.media/i.test(html)) return html;
    const doc = new DOMParser().parseFromString(`<body>${html}</body>`, 'text/html');
    doc.querySelectorAll('img').forEach((img) => {
        const src = img.getAttribute('src') || '';
        if (!/:\/\/[^/]*fal\.media\//i.test(src)) return;
        const parentA = img.closest('a');
        if (parentA) {
            parentA.setAttribute('href', src);
            parentA.setAttribute('data-asset-url', src);
            parentA.removeAttribute('target');
            parentA.classList.add('ab-asset-link');
        } else {
            const a = doc.createElement('a');
            a.setAttribute('href', src);
            a.setAttribute('data-asset-url', src);
            a.className = 'ab-asset-link';
            img.parentNode.insertBefore(a, img);
            a.appendChild(img);
        }
    });
    return doc.body.innerHTML;
}

// Delegated click for the asset links above (they live in v-html, so no direct
// binding). A plain left-click opens the asset modal in place; modified clicks
// (new tab / download) keep the native href to the image.
function onAssetClick(e) {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    const link = e.target.closest?.('.ab-asset-link');
    if (!link || !props.employee?.id) return;
    const url = link.getAttribute('data-asset-url');
    if (!url) return;
    e.preventDefault();
    openAsset({ employeeId: props.employee.id, url });
}
const renderMarkdown = (text) => linkAssetImages(groupSlideGallery(linkifyImages(DOMPurify.sanitize(marked.parse(text ?? '', { async: false })))));

// Per-block expand state, keyed by block index. A manual click is recorded here
// and always wins; until then a block falls back to its per-kind default (see
// defaultOpen). The Goal block stays collapsed by default.
const open = reactive({});
function keyFor(i) { return `b${i}`; }
function toggle(i) { const k = keyFor(i); open[k] = !isOpen(i); }
// A block's default expanded state, before any manual toggle:
//   · thinking  - open ONLY while it's the newest block in the turn, so the
//     reasoning reads live as it streams and then tucks itself away the instant
//     a later block (tool / goal / answer text / file) lands. A reloaded turn
//     always has a block after it, so historical thinking shows collapsed.
//     (Reverses the always-collapsed ENG-542 default.)
//   · creator-sourcing  - always open, so its phrased query (while running) and
//     its profile circles / notes (when done) are visible without a click.
//   · everything else (the Goal block)  - collapsed.
function defaultOpen(block, i) {
    if (!block) return false;
    if (block.kind === 'thinking') return i === props.blocks.length - 1;
    if (block.kind === 'tool' && isCreatorSourcing(block)) return true;
    return false;
}
function isOpen(i, block) {
    const k = keyFor(i);
    if (k in open) return open[k];
    return defaultOpen(block ?? props.blocks[i], i);
}

function thinkingBodyVisible(block, i) {
    return isOpen(i, block);
}
// Don't render empty/placeholder "Thinking" blocks (e.g. models that reason
// natively but return no summary text - the gateway already suppresses those,
// this is a belt-and-suspenders guard so we never show a bare "Thinking Complete").
function showThinking(block) {
    const t = (block.text || '').trim();
    return t.length > 0 && !t.includes('no summary text was returned');
}
// A tool row shows ONLY entities that carry a creative/post image, as compact
// thumbnails - never the raw query or text-only links. A text-result tool (a
// Reddit thread, a doc URL) therefore shows just its name. (ENG-561)
function previewEntities(block) {
    return (block.entities || []).filter((e) => e && thumbFor(e));
}

// Agent-authored / gateway URLs are often bare domains ("facebook.com/…"). In an
// <a href> a schemeless value resolves RELATIVE to the dashboard origin (→ our
// own domain, 404). Prefix https:// when the value looks like a host. (ENG-539)
function normUrl(raw) {
    const u = (raw ?? '').trim();
    if (!u) return '';
    if (/^[a-z][a-z0-9+.-]*:/i.test(u)) return u;   // has a scheme
    if (u.startsWith('//')) return 'https:' + u;
    if (u.startsWith('/')) return u;                // in-app relative
    const first = u.split('/', 1)[0];
    return first.includes('.') ? 'https://' + u : u;
}

// Some tool calls are subagent spawns; these rows are hidden from the chat
// timeline entirely (the "Working..." heartbeat still keeps the thread alive).
// Matches any name containing "spawn"/"subagent"/"sessions_spawn"/"delegate",
// plus a tool named exactly "task".
const SUBAGENT_RE = /(subagent|sub-agent|spawn|delegate)/i;
function isSubagentTool(name) {
    const n = (name || '').trim();
    if (SUBAGENT_RE.test(n)) return true;
    // The gateway humanizes tool titles ("task" → "Task…"), so strip the trailing
    // ellipsis/punctuation before the exact-match check - otherwise this branch
    // never fires and Task spawns keep their raw title. (ENG-530)
    return n.toLowerCase().replace(/[.…\s]+$/, '') === 'task';
}
// Normalize a tool name/title (dashes, underscores, ellipsis → single spaces).
function normName(name) { return String(name || '').replace(/[^a-z0-9]+/gi, ' ').trim().toLowerCase(); }

// Low-level plumbing that must never surface - mirrors the server denylist so any
// that slipped into an already-stored turn (e.g. `process`) is hidden too. (ENG-561)
// KB reads/searches are hidden (writes stay visible): full two-word forms so
// `kb append` ("Saving to the knowledge base") is never caught. Mirrors HiddenTools.php.
const HIDDEN_TOOLS = ['process', 'read', 'write', 'edit', 'exec', 'bash', 'shell', 'session status', 'multi tool', 'kb search', 'kb list', 'kb read', 'hybrid db search', 'hybrid db list', 'hybrid db read'];
function isHiddenTool(name) {
    const n = normName(name);
    return HIDDEN_TOOLS.some((d) => n === d || n.startsWith(d + ' '));
}

// Human-friendly tool label. The gateway emits "Tool - action"; turn it into a
// natural gerund phrase, e.g. "Assets - link" → "Linking assets". (ENG-561)
const ACTION_GERUND = {
    list: 'Listing', get: 'Opening', link: 'Linking', generate: 'Generating', edit: 'Editing',
    create: 'Creating', update: 'Updating', delete: 'Removing', search: 'Searching', fetch: 'Fetching',
    read: 'Reading', analyze: 'Analyzing', append: 'Saving', save: 'Saving', best: 'Finding top',
    company: 'Finding', top: 'Finding top', reviews: 'Reading', summary: 'Summarizing',
    comments: 'Reading', discover: 'Discovering', trends: 'Scanning', post: 'Reading', posts: 'Finding',
};
const TOOL_NOUN = {
    'assets': 'assets', 'image gen': 'images', 'meta ad library': 'Meta ads', 'tiktok ad library': 'TikTok ads',
    'google ad library': 'Google ads', 'pinterest ad library': 'Pinterest ads', 'linkedin ad library': 'LinkedIn ads',
    'social profile posts': 'social posts', 'reddit search': 'Reddit', 'quora search': 'Quora',
    'creative analyzer': 'the creative', 'hybrid db': 'the knowledge base', 'knowledge base': 'the knowledge base', 'appstore reviews': 'App Store reviews',
    'trustpilot reviews': 'Trustpilot reviews', 'amazon discovery': 'Amazon', 'catalog sync': 'the catalog',
    'creator sourcing': 'creators', 'evidence': 'evidence',
};
const FRIENDLY_OVERRIDE = {
    'hybrid db append': 'Saving to the knowledge base', 'hybrid db search': 'Searching the knowledge base',
    'hybrid db list': 'Reading the knowledge base', 'image gen edit': 'Editing an image',
    'knowledge base append': 'Saving to the knowledge base', 'knowledge base edit': 'Updating the knowledge base',
    'social profile posts top posts': 'Finding top posts',
    // Laravel-native runtime KB tools (ADR-0024 §19) - single-token names, no
    // "Tool - action" split, so map them here for a natural phrase.
    'kb append': 'Saving to the knowledge base', 'kb search': 'Searching the knowledge base',
    'kb list': 'Reading the knowledge base', 'kb read': 'Reading the knowledge base',
    'sync upsert': 'Syncing to your workspace', 'sync backfill': 'Syncing to your workspace',
    // Laravel-native runtime meta-tools (ADR-0024): single-token names that would
    // otherwise titleCase into ugly "Load_skill"/"Run_subtask" labels.
    'load skill': 'Load skill', 'run subtask': 'Delegating a subtask',
};
const titleCase = (s) => s.replace(/\b\w/g, (c) => c.toUpperCase());
function friendlyToolName(raw) {
    const stripped = String(raw || '').replace(/[.…\s]+$/, '').trim();
    if (!stripped) return 'Working…';
    const norm = normName(stripped);
    if (FRIENDLY_OVERRIDE[norm]) return FRIENDLY_OVERRIDE[norm];
    const parts = stripped.split(/\s+[\u2014\u2013-]\s+/);   // "Tool <em/en dash> action"
    if (parts.length >= 2) {
        const noun = TOOL_NOUN[normName(parts[0])] || parts[0].toLowerCase();
        const gerund = ACTION_GERUND[normName(parts.slice(1).join(' ')).split(' ')[0]];
        return gerund ? `${gerund} ${noun}` : titleCase(parts[0]);
    }
    return TOOL_NOUN[norm] ? `Using ${TOOL_NOUN[norm]}` : titleCase(stripped);
}
function displayName(block) {
    const n = block.name || 'Working…';
    return isSubagentTool(n) ? 'Running a subagent…' : friendlyToolName(n);
}
function thumbFor(entity) {
    return normUrl(entity.thumbnail || entity.image || '') || null;
}

// ── creator-sourcing (experiment): a collapsed-by-default tool block whose body
// reveals the phrased query while running and profile-picture circles when done.
// Scoped to this one tool by name; every other tool keeps its existing row. ──
function isCreatorSourcing(block) { return normName(block.name) === 'creator sourcing'; }
// Header label per action, swapping running → done (mirrors "Thinking" → "Thinking Complete").
const CREATOR_LABELS = {
    find_creators: ['Finding creators', 'Creators'],
    audience_geography: ['Checking audience', 'Audience'],
    profile_brief: ['Checking creator fit', 'Creator fit'],
};
function creatorLabel(block) {
    const [running, done] = CREATOR_LABELS[block.action] || CREATOR_LABELS.find_creators;
    return block.status === 'running' ? running : done;
}
// Entities tagged type=creator (find_creators) render as circles; type=note
// (audience/profile summaries) render as a text line. Turns stored before the tag
// existed fall back on shape: a url/thumbnail ⇒ creator, label-only ⇒ note.
function creatorCircles(block) {
    return (block.entities || []).filter((e) => e && (e.type === 'creator' || (e.type == null && (e.url || e.thumbnail))));
}
function creatorNotes(block) {
    return (block.entities || []).filter((e) => e && (e.type === 'note' || (e.type == null && e.label && !e.url && !e.thumbnail)));
}
// Per-circle avatar error: IG/TikTok profile-photo URLs rotate, so a 404 swaps to
// a monogram rather than removing the creator (the count must stay honest).
const circleErr = reactive({});
function onCircleError(i, k) { circleErr[`c${i}_${k}`] = true; }
function circleShowImg(i, k, e) { return !!thumbFor(e) && !circleErr[`c${i}_${k}`]; }
function circleInitials(e) {
    const h = String(e.label || '').replace(/^@/, '').trim();
    return h ? h.slice(0, 2).toUpperCase() : '?';
}
// Deterministic hue from the handle so a creator keeps the same monogram color.
function circleColor(e) {
    const s = String(e.label || '');
    let h = 0;
    for (let n = 0; n < s.length; n++) h = (h * 31 + s.charCodeAt(n)) % 360;
    return `hsl(${h}, 60%, 56%)`;
}

const WORKSPACE_PATH_RE = /(?:\/home\/forge\/\.openclaw\/workspace|~\/\.openclaw\/workspace)\/[A-Za-z0-9._/-]+/g;
const UNDOWNLOADABLE = new Set(['SOUL.md', 'MEMORY.md', 'IDENTITY.md', 'USER.md', 'AGENTS.md', 'HEARTBEAT.md', 'TOOLS.md']);
const answerText = computed(() => props.blocks.filter((b) => b.kind === 'text').map((b) => b.text).join('\n'));
const fileLinks = computed(() => {
    if (!props.employee) return [];
    const out = new Map();
    for (const raw of answerText.value.match(WORKSPACE_PATH_RE) || []) {
        const path = raw.replace(/[.,;:)\]]+$/, '');
        const name = path.split('/').pop();
        if (!name || name.startsWith('.') || UNDOWNLOADABLE.has(name)) continue;
        if (!out.has(path)) out.set(path, { name, url: route('employees.chat.file', { employee: props.employee.id, path }) });
    }
    return [...out.values()];
});

// A thumbnail that fails to load (expired CDN URL) removes its whole tile, so we
// never leave a broken-image icon polluting the row.
function onThumbError(e) { e.target.closest('.ab-preview')?.remove(); }

// Human-readable byte size for a delivered-file card (ENG-606).
function formatSize(bytes) {
    const n = Number(bytes) || 0;
    if (n < 1024) return `${n} B`;
    if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
    return `${(n / (1024 * 1024)).toFixed(1)} MB`;
}
</script>

<template>
    <div class="ab" @click="onAssetClick">
        <template v-for="(block, i) in blocks" :key="i">
            <!-- Thinking -->
            <div v-if="block.kind === 'thinking' && showThinking(block)" class="ab-think">
                <button type="button" class="ab-think-head" @click="toggle(i)">
                    <ChevronRight class="ab-chev" :class="{ 'ab-chev--open': thinkingBodyVisible(block, i) }" />
                    <span class="ab-think-label" :class="{ 'ab-think-label--live': !block.done }">
                        {{ block.done ? 'Thinking Complete' : 'Thinking' }}
                    </span>
                </button>
                <div v-if="thinkingBodyVisible(block, i) && block.text" class="ab-think-body"><div class="md" v-html="renderMarkdown(block.text)"></div></div>
            </div>

            <!-- Goal (ENG-547): structurally the SAME element as Thinking - a
                 chevron + collapsed header that opens to the body - differing only
                 in color (pink) and the "Goal set" label. No card, no icon. -->
            <div v-else-if="block.kind === 'goal' && (block.text || '').trim()" class="ab-goal">
                <button type="button" class="ab-goal-head" @click="toggle(i)">
                    <ChevronRight class="ab-chev ab-chev--goal" :class="{ 'ab-chev--open': isOpen(i) }" />
                    <span>Goal set</span>
                </button>
                <div v-if="isOpen(i)" class="ab-goal-body md" v-html="renderMarkdown(block.text)"></div>
            </div>

            <!-- creator-sourcing (experiment): a collapsed-by-default chevron (like
                 Thinking). The body reveals the phrased query while running, then
                 profile-picture circles when done (find_creators) or a short text
                 summary (audience_geography / profile_brief). Circles link to each
                 creator's profile; a rotated/expired avatar degrades to a monogram. -->
            <div v-else-if="block.kind === 'tool' && isCreatorSourcing(block)" class="ab-cr">
                <button type="button" class="ab-cr-head" @click="toggle(i)">
                    <ChevronRight class="ab-chev" :class="{ 'ab-chev--open': isOpen(i) }" />
                    <span class="ab-cr-icon">
                        <Loader2 v-if="block.status === 'running'" class="ab-spin" />
                        <CircleAlert v-else-if="block.status === 'error'" class="ab-tool-err" />
                        <CheckCircle2 v-else />
                    </span>
                    <span class="ab-cr-name" :class="{ 'ab-cr-name--live': block.status === 'running' }">{{ creatorLabel(block) }}</span>
                </button>
                <div v-if="isOpen(i)" class="ab-cr-body">
                    <div v-if="block.status === 'running'" class="ab-cr-query">{{ block.query || 'Working…' }}</div>
                    <template v-else>
                        <div v-if="creatorCircles(block).length" class="ab-cr-circles">
                            <a v-for="(e, k) in creatorCircles(block)" :key="k" :href="normUrl(e.url) || undefined"
                               :target="e.url ? '_blank' : undefined" rel="noopener noreferrer" class="ab-cr-circle">
                                <img v-if="circleShowImg(i, k, e)" :src="thumbFor(e)" alt="" class="ab-cr-img" loading="lazy" @error="onCircleError(i, k)" />
                                <span v-else class="ab-cr-mono" :style="`background:${circleColor(e)}`">{{ circleInitials(e) }}</span>
                            </a>
                        </div>
                        <div v-for="(e, k) in creatorNotes(block)" :key="'n' + k" class="ab-cr-note">{{ e.label }}</div>
                        <div v-if="!creatorCircles(block).length && !creatorNotes(block).length && block.query" class="ab-cr-query">{{ block.query }}</div>
                    </template>
                </div>
            </div>

            <!-- Tool call: just a status icon + a human-friendly name. Any result
                 entity that carries a creative/post image renders as a small
                 clickable thumbnail beneath it; the raw query and text-only links
                 are dropped. Low-level plumbing (e.g. `process`) never renders. -->
            <div v-else-if="block.kind === 'tool' && !isHiddenTool(block.name) && !isSubagentTool(block.name)" class="ab-tool">
                <div class="ab-tool-head">
                    <span class="ab-tool-icon">
                        <Loader2 v-if="block.status === 'running'" class="ab-spin" />
                        <CircleAlert v-else-if="block.status === 'error'" class="ab-tool-err" />
                        <CheckCircle2 v-else />
                    </span>
                    <span class="ab-tool-name">{{ displayName(block) }}</span>
                </div>
                <div v-if="previewEntities(block).length" class="ab-tool-previews">
                    <a v-for="(e, k) in previewEntities(block)" :key="k" :href="normUrl(e.url) || undefined" :target="e.url ? '_blank' : undefined" rel="noopener noreferrer" class="ab-preview" :title="e.label || undefined">
                        <img :src="thumbFor(e)" alt="" class="ab-preview-thumb" loading="lazy" @error="onThumbError" />
                    </a>
                </div>
            </div>

            <!-- Text / answer -->
            <div v-else-if="block.kind === 'text' && block.text" class="ab-text">
                <!-- Markdown is rendered live as the message streams (ENG-525), so
                     formatting/images appear in real time rather than snapping in
                     once the turn completes. A caret trails the streaming tail. -->
                <div class="md" v-html="renderMarkdown(block.text)"></div>
                <span v-if="streaming && i === blocks.length - 1" class="ab-caret ab-caret--trailing" />
            </div>

            <!-- File (ENG-606, ADR-0024 §40): a delivered file the user can
                 download. The url is a short-lived signed link the server
                 re-mints from the durable path on every read. -->
            <a v-else-if="block.kind === 'file'" :href="block.url || undefined" class="ab-file ab-file--card" :download="block.name">
                <Download class="ab-file-icon" />
                <span class="ab-file-meta">
                    <span class="ab-file-name">{{ block.name }}</span>
                    <span v-if="block.size" class="ab-file-size">{{ formatSize(block.size) }}</span>
                </span>
            </a>
        </template>

        <!-- Download buttons for any workspace files the answer referenced -->
        <div v-if="!streaming && fileLinks.length" class="ab-files">
            <a v-for="f in fileLinks" :key="f.url" :href="f.url" class="ab-file">
                <Download class="ab-file-icon" />{{ f.name }}
            </a>
        </div>
    </div>
</template>

<style scoped>
.ab { display: flex; flex-direction: column; gap: 14px; color: #1a1a1a; }

/* ── Thinking ── */
.ab-think { }
.ab-think-head {
    display: inline-flex; align-items: center; gap: 8px;
    background: none; border: 0; padding: 0; cursor: pointer;
    color: #9a9a9a; font-size: 13.5px;
}
.ab-think-head:hover { color: #6f6f6f; }
.ab-chev { width: 16px; height: 16px; transition: transform 0.18s ease; color: #b0b0b0; }
.ab-chev--open { transform: rotate(90deg); }
.ab-think-label { }
.ab-think-label--live { color: #6f6f6f; }
.ab-think-label--live::after {
    content: '…'; display: inline-block; animation: ab-pulse 1.4s ease-in-out infinite;
}
.ab-think-body {
    margin: 8px 0 0 24px; padding-left: 12px; border-left: 2px solid #ececec;
    color: #8a8a8a; font-size: 13px; line-height: 1.6;
}
/* Thinking renders markdown too (ENG-526) but stays muted/smaller than the answer. */
.ab-think-body .md { color: #8a8a8a; font-size: 13px; line-height: 1.6; }
.ab-think-body .md :deep(p), .ab-think-body .md :deep(ul), .ab-think-body .md :deep(ol) { margin: 0 0 0.5rem; }
.ab-think-body .md :deep(p:last-child), .ab-think-body .md :deep(ul:last-child), .ab-think-body .md :deep(ol:last-child) { margin-bottom: 0; }
.ab-think-body .md :deep(h1), .ab-think-body .md :deep(h2), .ab-think-body .md :deep(h3) { font-size: 1em; font-weight: 700; margin: 0.6rem 0 0.3rem; color: #6f6f6f; }

/* ── Goal (ENG-547): the SAME element as Thinking - identical layout/sizing -
   differing ONLY in color (pink) and the "Goal set" label. No card, no icon. ── */
.ab-goal { }
.ab-goal-head {
    display: inline-flex; align-items: center; gap: 8px;
    background: none; border: 0; padding: 0; cursor: pointer;
    color: #ec4899; font-size: 13.5px; font-weight: 700;
}
.ab-goal-head:hover { color: #db2777; }
.ab-chev--goal { color: #ec4899; }
.ab-goal-body { margin: 8px 0 0 24px; padding-left: 12px; border-left: 2px solid rgba(236, 72, 153, 0.35); }
.ab-goal-body.md { color: #8a8a8a; font-size: 13px; line-height: 1.6; }
.ab-goal-body.md :deep(p), .ab-goal-body.md :deep(ul), .ab-goal-body.md :deep(ol) { margin: 0 0 0.5rem; }
.ab-goal-body.md :deep(p:last-child), .ab-goal-body.md :deep(ul:last-child), .ab-goal-body.md :deep(ol:last-child) { margin-bottom: 0; }
.ab-goal-body.md :deep(ol), .ab-goal-body.md :deep(ul) { padding-left: 1.1rem; }

/* ── Tool call: status icon + name, plus a compact image-only preview strip. ── */
.ab-tool { }
.ab-tool-head { display: flex; align-items: center; gap: 10px; }
.ab-tool-icon { display: inline-flex; color: #b7b7b7; }
.ab-tool-icon :deep(svg) { width: 17px; height: 17px; }
.ab-tool-err { color: #e0736a; }
.ab-tool-name { font-size: 14.5px; color: #1f1f1f; }
.ab-tool-previews { display: flex; flex-wrap: wrap; gap: 6px; margin: 6px 0 0 27px; }
.ab-preview { display: block; line-height: 0; }
.ab-preview-thumb { width: 44px; height: 44px; border-radius: 8px; object-fit: cover; background: #f2f2f2; border: 1px solid #ececec; }
.ab-preview:hover .ab-preview-thumb { border-color: #cfcfcf; }

/* ── creator-sourcing (experiment): collapsible chevron + profile circles. ── */
.ab-cr { }
.ab-cr-head {
    display: inline-flex; align-items: center; gap: 8px;
    background: none; border: 0; padding: 0; cursor: pointer;
    color: #1f1f1f; font-size: 14.5px;
}
.ab-cr-icon { display: inline-flex; color: #b7b7b7; }
.ab-cr-icon :deep(svg) { width: 16px; height: 16px; }
.ab-cr-name--live::after { content: '…'; display: inline-block; animation: ab-pulse 1.4s ease-in-out infinite; }
.ab-cr-body { margin: 8px 0 0 24px; }
.ab-cr-query { color: #6f6f6f; font-size: 13px; line-height: 1.5; }
.ab-cr-circles { display: flex; flex-wrap: wrap; gap: 8px; }
.ab-cr-circle {
    display: inline-flex; align-items: center; justify-content: center;
    width: 34px; height: 34px; border-radius: 999px; overflow: hidden;
    background: #f2f2f2; border: 1px solid #ececec; text-decoration: none;
}
.ab-cr-circle:hover { border-color: #cfcfcf; }
.ab-cr-img { width: 100%; height: 100%; object-fit: cover; }
.ab-cr-mono {
    width: 100%; height: 100%; display: flex; align-items: center; justify-content: center;
    color: #fff; font-size: 12px; font-weight: 600; letter-spacing: 0.02em;
}
.ab-cr-note { color: #4a4a4a; font-size: 13px; line-height: 1.6; }

/* ── Answer / narration text ── */
.ab-text { font-size: 14.5px; line-height: 1.62; color: #1a1a1a; }
.ab-stream { white-space: pre-wrap; }
.ab-caret {
    display: inline-block; width: 7px; height: 1.05em; margin-left: 2px; vertical-align: text-bottom;
    background: #c9c9c9; animation: ab-blink 1s step-end infinite;
}

/* ── File downloads ── */
.ab-files { display: flex; flex-wrap: wrap; gap: 8px; }
.ab-file {
    display: inline-flex; align-items: center; gap: 7px; font-size: 13px; color: #1a1a1a;
    padding: 6px 12px; background: #fff; border: 1px solid #e6e6e6; border-radius: 10px; text-decoration: none;
}
.ab-file:hover { background: #fafafa; }
.ab-file-icon { width: 14px; height: 14px; color: #8a8a8a; }

/* Delivered-file card (ENG-606): a slightly larger standalone block with the
   file name and its size stacked. */
.ab-file--card { align-items: center; gap: 10px; padding: 10px 14px; max-width: 340px; }
.ab-file--card .ab-file-icon { width: 18px; height: 18px; }
.ab-file-meta { display: flex; flex-direction: column; min-width: 0; }
.ab-file-name { font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.ab-file-size { font-size: 11.5px; color: #9a9a9a; }

.ab-spin { animation: ab-rotate 0.9s linear infinite; }
@keyframes ab-rotate { to { transform: rotate(360deg); } }
@keyframes ab-blink { 0%, 100% { opacity: 1; } 50% { opacity: 0; } }
@keyframes ab-pulse { 0%, 100% { opacity: 0.4; } 50% { opacity: 1; } }

/* ── Markdown (light, roomy - matches the reference answer styling) ── */
.md { font-size: 14.5px; line-height: 1.62; color: #1a1a1a; }
.md :deep(p) { margin: 0 0 0.85rem; }
.md :deep(p:last-child) { margin-bottom: 0; }
.md :deep(ul), .md :deep(ol) { margin: 0 0 0.85rem; padding-left: 1.4rem; }
.md :deep(ul) { list-style: disc; }
.md :deep(ol) { list-style: decimal; }
.md :deep(li) { margin: 0.25rem 0; }
.md :deep(a) { color: #2563eb; text-decoration: underline; }
.md :deep(strong) { font-weight: 700; }
.md :deep(code) { font-family: ui-monospace, 'SF Mono', 'JetBrains Mono', monospace; font-size: 0.86em; background: #f0f0f0; padding: 0.12em 0.38em; border-radius: 5px; }
.md :deep(pre) { background: #1c1c1e; color: #f5f5f5; padding: 0.85rem 1rem; border-radius: 12px; overflow-x: auto; margin: 0 0 0.85rem; }
.md :deep(pre code) { background: none; padding: 0; color: inherit; font-size: 0.84em; }
.md :deep(h1), .md :deep(h2), .md :deep(h3) { font-weight: 700; margin: 1.4rem 0 0.7rem; line-height: 1.3; }
.md :deep(h1) { font-size: 1.55em; letter-spacing: -0.01em; }
.md :deep(h2) { font-size: 1.32em; letter-spacing: -0.01em; }
.md :deep(h3) { font-size: 1.1em; }
.md :deep(h1:first-child), .md :deep(h2:first-child), .md :deep(h3:first-child) { margin-top: 0; }
.md :deep(blockquote) { border-left: 3px solid #e5e5e5; padding-left: 1rem; margin: 0 0 0.85rem; color: #6f6f6f; }
.md :deep(hr) { border: none; border-top: 1px solid #ececec; margin: 1.4rem 0; }
.md :deep(img) { max-width: 100%; max-height: 240px; height: auto; border-radius: 8px; object-fit: contain; }
/* A generated-asset image opens the app-wide asset modal (image + CTAs). */
.md :deep(.ab-asset-link) { display: inline-block; cursor: pointer; line-height: 0; }
.md :deep(.ab-asset-link:hover img) { opacity: 0.92; }

/* Carousel gallery (ENG-561): a run of "Slide N" + image collapses into a compact
   side-by-side, wrapping strip of scaled thumbnails instead of stacked full-width. */
.md :deep(.md-gallery) { display: flex; flex-wrap: wrap; gap: 10px; margin: 0.4rem 0 1rem; }
.md :deep(.md-slide) { display: block; text-decoration: none; }
.md :deep(.md-slide img) { display: block; height: 170px; width: auto; max-width: 100%; margin: 0; border-radius: 10px; object-fit: cover; border: 1px solid #ececec; }
.md :deep(.md-slide:hover img) { border-color: #cfcfcf; }
.md :deep(.md-slide-cap) { display: block; margin-top: 4px; font-size: 11px; color: #9a9a9a; text-align: center; }

/* GFM tables - bordered, light header, roomy cells (matches the reference) */
.md :deep(table) { border-collapse: separate; border-spacing: 0; margin: 0.4rem 0 1rem; width: 100%; display: block; overflow-x: auto; border: 1px solid #e8e8e8; border-radius: 10px; font-size: 13.5px; }
.md :deep(thead) { background: #f7f7f7; }
.md :deep(th) { text-align: left; font-weight: 600; color: #3a3a3a; padding: 11px 16px; border-bottom: 1px solid #e8e8e8; border-right: 1px solid #f0f0f0; }
.md :deep(td) { padding: 12px 16px; border-bottom: 1px solid #f0f0f0; border-right: 1px solid #f0f0f0; vertical-align: top; color: #262626; }
.md :deep(th:last-child), .md :deep(td:last-child) { border-right: none; }
.md :deep(tbody tr:last-child td) { border-bottom: none; }
.md :deep(em) { font-style: italic; }

@media (prefers-reduced-motion: reduce) {
    .ab-spin, .ab-caret, .ab-think-label--live::after { animation: none; }
    .ab-chev { transition: none; }
}
</style>
