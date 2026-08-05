/**
 * Poll reconciliation for the employee chat (ENG-547 goal card / ADR-0019 turns).
 *
 * The chat page runs a ~4s background poll of `GET .../chat/poll` alongside the
 * live SSE turn stream. This module is the pure decision layer that turns one
 * poll response into a "plan" of what the page should apply — extracted from
 * `Chat.vue::pollOnce` so the branch logic can be unit-tested without a browser
 * (same split as `outputLocation.js`). `Chat.vue` owns the side effects
 * (mutating refs, `normalize()`, scroll); this owns the rules.
 *
 * The rule that matters (the bug this module pins down): the SSE stream does NOT
 * carry `goal_state`, so this poll is the ONLY path that moves the pinned goal
 * card. It therefore reconciles `goal_state` even while a turn is in flight
 * (`sending`). Everything else — the "working…" status and appended transcript
 * rows — is owned by the live SSE stream while a turn streams, so it stays gated
 * behind `sending` (appending polled rows mid-turn would duplicate the streaming
 * assistant message).
 */

/**
 * @param {object} data  parsed poll JSON: { goal_state?, working?, is_synced?, messages? }
 * @param {object} ctx
 * @param {boolean}  ctx.sending      a turn is streaming over SSE right now
 * @param {number}   ctx.lastSeenId   the poll cursor (highest message id already shown)
 * @param {number[]} ctx.existingIds  ids currently in the transcript (for dedup)
 * @returns {{
 *   goal: { changed: boolean, value: any },
 *   working: (boolean|undefined),
 *   isSynced: (boolean|undefined),
 *   messages: object[],
 *   lastSeenId: number,
 *   scroll: boolean,
 * }}
 */
export function reconcilePoll(data, { sending, lastSeenId, existingIds = [] }) {
    const plan = {
        goal: { changed: false, value: undefined },
        working: undefined,
        isSynced: undefined,
        messages: [],
        lastSeenId,
        scroll: false,
    };

    // Goal + todo card — reconciled ALWAYS, even mid-turn. The live SSE stream
    // doesn't carry goal_state, so this is the only thing that can move the
    // pinned card while a turn is in flight. `undefined` means the poll didn't
    // report it (leave the card as-is); `null` is a real value (goal cleared).
    if (data.goal_state !== undefined) {
        plan.goal = { changed: true, value: data.goal_state };
    }

    // Everything below reconciles the transcript / live status, which the SSE
    // stream owns while a turn streams — gate it on `sending`.
    if (sending) return plan;

    if (typeof data.working === 'boolean') plan.working = data.working;
    if (typeof data.is_synced === 'boolean') plan.isSynced = data.is_synced;

    // Append rows past the cursor, de-duped against what's already shown. The
    // cursor advances on every id it steps past (mirroring the in-place loop),
    // so an id already in the transcript still moves the cursor without being
    // re-appended, and an out-of-order lower id is skipped by the `<=` guard.
    let cursor = lastSeenId;
    const seen = new Set(existingIds);
    for (const m of data.messages || []) {
        if (m.id <= cursor) continue;
        cursor = m.id;
        if (seen.has(m.id)) continue;
        seen.add(m.id);
        plan.messages.push(m);
        plan.scroll = true;
    }
    plan.lastSeenId = cursor;

    return plan;
}
