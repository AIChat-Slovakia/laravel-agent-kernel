<script setup>
/**
 * Goal + todo card docked directly above the chat input (ENG-547 goal_state).
 *
 * Goal headline + a collapsible checklist. Data is the conversation's
 * goal_state: { goal, todos: [{ text, done }] }. The schema is binary
 * done/not-done (no "in progress" state), so we treat the FIRST unfinished
 * todo as the current one for emphasis only.
 */
import { ref, computed } from 'vue';
import { ChevronDown, Check } from 'lucide-vue-next';

const props = defineProps({
    goalState: { type: Object, default: null },
});

// Open by default so the todo checklist is visible without a click; the user can
// still collapse it via the header.
const expanded = ref(true);

const hasGoal = computed(() => !!(props.goalState && props.goalState.goal));
const goalText = computed(() => props.goalState?.goal ?? '');
const todos = computed(() => (Array.isArray(props.goalState?.todos) ? props.goalState.todos : []));
const total = computed(() => todos.value.length);
const doneCount = computed(() => todos.value.filter((t) => t.done).length);
const activeIndex = computed(() => todos.value.findIndex((t) => !t.done));

function stateOf(i) {
    if (todos.value[i]?.done) return 'done';
    if (i === activeIndex.value) return 'active';
    return 'pending';
}
</script>

<template>
    <div v-if="hasGoal" class="gh" :class="{ open: expanded }">
        <button
            type="button" class="gh-head" :aria-expanded="expanded"
            @click="total && (expanded = !expanded)"
        >
            <span class="gh-lbl">Goal</span>
            <span class="gh-goal">{{ goalText }}</span>
            <span v-if="total" class="gh-count">{{ doneCount }}/{{ total }}</span>
            <ChevronDown v-if="total" class="gh-chev h-[14px] w-[14px]" />
        </button>

        <ul v-if="expanded && total" class="gh-list">
            <li v-for="(t, i) in todos" :key="i" class="gh-item" :class="stateOf(i)">
                <span class="gh-box">
                    <Check v-if="t.done" class="h-[11px] w-[11px]" />
                    <span v-else-if="i === activeIndex" class="gh-spin"></span>
                </span>
                <span class="gh-txt">{{ t.text }}</span>
            </li>
        </ul>
    </div>
</template>

<style scoped>
.gh {
    font-family: 'Inter', system-ui, sans-serif;
    color: #1a1a1a;
    margin-bottom: 8px;
    background: #fff;
    border: 1px solid #e8e8e8;
    border-radius: 12px;
    padding: 9px 12px;
    box-shadow: 0 2px 10px rgba(0, 0, 0, 0.05);
}

.gh-head {
    width: 100%; display: flex; align-items: center; gap: 9px;
    background: none; border: 0; padding: 0; cursor: pointer; text-align: left; color: inherit; font: inherit;
}
.gh-lbl { font-size: 9px; letter-spacing: 0.13em; text-transform: uppercase; color: #a8a8a8; font-weight: 600; flex-shrink: 0; }
.gh-goal { flex: 1; min-width: 0; font-size: 13px; font-weight: 600; letter-spacing: -0.01em; line-height: 1.35; }
.gh-count { font-size: 11px; color: #9a9a9a; font-variant-numeric: tabular-nums; flex-shrink: 0; }
.gh-chev { color: #b0b0b0; flex-shrink: 0; transition: transform 0.18s ease; }
.gh.open .gh-chev { transform: rotate(180deg); }

.gh-list { list-style: none; margin: 8px 0 0; padding: 8px 0 1px; border-top: 1px solid #f1f1f1; display: flex; flex-direction: column; gap: 0; }
.gh-item { display: flex; align-items: center; gap: 9px; padding: 4px 5px; border-radius: 7px; font-size: 12.5px; }
.gh-box { flex-shrink: 0; width: 16px; height: 16px; border-radius: 5px; border: 1.5px solid #d8d8d8; display: grid; place-items: center; color: #fff; }
.gh-item.done .gh-box { background: #15a34a; border-color: #15a34a; }
.gh-item.done .gh-txt { color: #a0a0a0; text-decoration: line-through; text-decoration-color: #dadada; }
.gh-item.active { background: rgba(236, 72, 153, 0.06); }
.gh-item.active .gh-box { border-color: #ec4899; }
.gh-item.active .gh-txt { color: #1a1a1a; font-weight: 550; }
.gh-item.pending .gh-txt { color: #666; }
.gh-txt { min-width: 0; }
.gh-spin { width: 10px; height: 10px; border-radius: 50%; border: 2px solid #ec4899; border-top-color: transparent; animation: gh-spin 0.8s linear infinite; }

@keyframes gh-spin { to { transform: rotate(360deg); } }
@media (prefers-reduced-motion: reduce) { .gh-spin { animation: none !important; } }
</style>
