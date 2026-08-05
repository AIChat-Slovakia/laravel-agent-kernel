import { reactive } from 'vue'
import { useToast } from '@/Components/ui/toast'
import { csrfHeaders } from '@/lib/csrf'

/**
 * Fire a chat turn in the background WITHOUT navigating to the chat page (ENG-546).
 *
 * Option A (ADR-0041 §C/§G): the card actions POST `employees.chat.stream`, which
 * now DISPATCHES a queued turn and returns 202 with the turn id (no inline SSE).
 * The "Started" popup fires on that 202; the "finished" toast/chime/badge fire
 * when the turn actually settles, which we learn by watching the durable row via
 * the DB-backed `employees.chat.tail` endpoint. Because the app is an Inertia SPA,
 * an in-flight fetch survives client-side navigation, so the watch keeps running
 * (and still notifies) even after the user moves to another page.
 *
 * A single module-level store lets the app shell render the sidebar "Started"
 * popup + the Chat-icon unread badge + the completion toast/chime globally.
 */
const store = reactive({
    unread: 0,        // completed dispatches not yet acknowledged (Chat-icon badge)
    startedAt: 0,     // bumped when a dispatch's turn begins (opens the floating card)
    lastResultHint: '', // where the result lands, shown in the card
    lastLabel: '',    // the action's name, shown in the floating card
    lastConversationId: null, // the new chat thread, for the "View task in chat" link
    lastEmployeeId: null,     // agent the thread belongs to (to build the chat route)
})

const SOUND_KEY = 'selzee:notif-sound'
export function soundEnabled() { return localStorage.getItem(SOUND_KEY) === '1' }
export function setSoundEnabled(on) { localStorage.setItem(SOUND_KEY, on ? '1' : '0') }
export function acknowledgeDispatches() { store.unread = 0 }
export function dispatchStore() { return store }

// A soft two-note chime via WebAudio - no bundled asset. Off by default.
function chime() {
    try {
        const Ctx = window.AudioContext || window['webkitAudioContext']
        if (!Ctx) return
        const ctx = new Ctx()
        const now = ctx.currentTime
        ;[[660, 0], [880, 0.12]].forEach(([freq, at]) => {
            const osc = ctx.createOscillator()
            const gain = ctx.createGain()
            osc.type = 'sine'
            osc.frequency.value = freq
            gain.gain.setValueAtTime(0.0001, now + at)
            gain.gain.exponentialRampToValueAtTime(0.12, now + at + 0.02)
            gain.gain.exponentialRampToValueAtTime(0.0001, now + at + 0.22)
            osc.connect(gain).connect(ctx.destination)
            osc.start(now + at)
            osc.stop(now + at + 0.24)
        })
        setTimeout(() => ctx.close().catch(() => {}), 800)
    } catch { /* audio is best-effort */ }
}

export function useAgentDispatch() {
    const { toast } = useToast()

    /**
     * Start a turn in the background. Returns a reactive task the caller watches
     * to drive its button: status 'starting' → 'started' (turn began, show
     * "Started ✓" + popup) → 'done' | 'error'.
     *
     * @param {string} employeeId
     * @param {string} message         full markdown brief
     * @param {{label?: string, resultHint?: string}} opts
     */
    function dispatch(employeeId, message, opts = {}) {
        const label = opts.label || 'task'
        const resultHint = opts.resultHint || 'Work Review'
        const task = reactive({ status: 'starting', conversationId: null, error: null })

        run()
        return task

        async function run() {
            try {
                const res = await fetch(route('employees.chat.stream', employeeId), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        ...csrfHeaders(),
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    // conversation_id null → a fresh thread, exactly like the chat
                    // page's "new chat" path.
                    body: JSON.stringify({ message, images: [], files: [], conversation_id: null }),
                })
                const d = await res.json().catch(() => ({}))
                if (!res.ok) { task.status = 'error'; task.error = d.message ?? d.error ?? null; return }

                const conversationId = d.conversation?.id ?? d.conversation_id ?? null
                task.conversationId = conversationId

                // Dispatch-time failure (Redis down, ADR-0041 §G): the row was
                // settled `failed` server-side and nothing will ever run it. This
                // is checked BEFORE the "Started" UI - a 202 is not by itself a
                // start, and opening the floating "Started" card for a turn that
                // never began sends the user to an empty thread.
                if (d.run_status === 'failed') { task.error = 'The agent could not be reached.'; task.status = 'done'; return }

                // The turn is really queued: fire the "Started" popup now.
                if (task.status === 'starting') {
                    task.status = 'started'
                    store.startedAt = Date.now()
                    store.lastResultHint = resultHint
                    store.lastLabel = label
                    store.lastConversationId = conversationId
                    store.lastEmployeeId = employeeId
                }

                // Watch the durable row to completion so the global finished
                // toast/chime/badge still fire (the POST no longer streams to the end).
                const outcome = conversationId && d.assistant_message_id
                    ? await watchToCompletion(employeeId, conversationId, d.assistant_message_id)
                    : null

                task.status = 'done'

                // Only a turn that actually COMPLETED is worth celebrating. The watch
                // reports how the row settled, because "stopped being live" covers
                // failed and cancelled too - announcing "your X is ready" (plus a
                // chime and an unread badge) for a turn that died, or that the user
                // stopped, sends them to an empty thread. A null outcome means we
                // could not observe the settle at all (tail fetch failed, or a stale
                // row whose producer crashed), which is equally not a success.
                if (outcome !== 'complete') {
                    if (outcome === 'failed') task.error = 'The agent could not finish this task.'
                    if (outcome === 'cancelled') task.error = 'This task was stopped.'

                    return
                }

                store.unread++
                toast({ title: 'Selzee finished', description: `Your ${label} is ready in Chat.` })
                if (soundEnabled()) chime()
            } catch (e) {
                // A failure after the turn was launched still counts as launched
                // work; only a pre-launch failure is a hard error the button surfaces.
                task.status = task.status === 'starting' ? 'error' : 'done'
            }
        }
    }

    /**
     * Follow a queued turn's durable row via the DB-backed tail until it settles,
     * and report HOW it settled: the terminal run_status ('complete' | 'failed' |
     * 'cancelled'), or null when the settle could not be observed (tail fetch
     * failed, or the row reports null because its producer went stale). A long
     * queue wait spans several tail windows, so re-open until terminal. Read-only -
     * it never drives the turn.
     *
     * Returning the outcome rather than just resolving is the point: leaving the
     * live set is NOT the same as succeeding, and the caller's toast/chime/badge
     * must only fire for a real completion.
     */
    async function watchToCompletion(employeeId, conversationId, messageId) {
        const LIVE = ['queued', 'waiting', 'streaming']
        for (;;) {
            const res = await fetch(route('employees.chat.tail', { employee: employeeId, conversation_id: conversationId, message_id: messageId }), {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            })
            if (!res.ok) return null
            const reader = res.body.getReader()
            const decoder = new TextDecoder()
            let buf = ''
            let stillLive = false
            let settledAs = null
            for (;;) {
                const { value, done } = await reader.read()
                if (done) break
                buf += decoder.decode(value, { stream: true })
                let nl
                while ((nl = buf.indexOf('\n\n')) !== -1) {
                    const frame = buf.slice(0, nl); buf = buf.slice(nl + 2)
                    const line = frame.split('\n').find((l) => l.startsWith('data:'))
                    if (!line) continue
                    let evt; try { evt = JSON.parse(line.slice(5).trim()) } catch { continue }
                    if (evt.type === 'snapshot' || evt.done) {
                        stillLive = LIVE.includes(evt.run_status)
                        settledAs = stillLive ? null : (evt.run_status ?? null)
                    }
                }
            }
            if (!stillLive) return settledAs // settled - done watching
            // Still live but the tail window closed (long queue wait / stale): re-open.
        }
    }

    return { dispatch }
}
