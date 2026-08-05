/**
 * What a live-but-not-yet-producing chat turn says under its loader (ENG-833).
 *
 * Extracted from `Chat.vue` for the same reason as `chatPoll.js`: this is a pure
 * rule with branches that regressed silently once already. A queued turn used to
 * render as three bare dots — visually identical to "thinking" — so an ask sitting
 * behind another turn looked stuck, with nothing telling the user it would start
 * on its own. The only labelled state was `waiting`, which a second turn never
 * reached, so the copy was effectively dead.
 */

export const QUEUED_BEHIND_LABEL = 'Waiting for other task to finish, then I’ll get to work!';

/**
 * The label for the content-less loader of `messages[i]`, or '' for the ordinary
 * thinking loader.
 *
 * Deliberately NOT "any non-streaming live status": `queued` on the FIRST live
 * turn is just the sub-second hop to a worker, and labelling that would flash the
 * queue copy on every single send.
 *
 * @param {Array<{role: string, streaming?: boolean, runStatus?: string|null}>} messages
 * @param {number} i  index of the turn being rendered
 * @returns {string}
 */
export function pendingLabel(messages, i) {
    const m = messages?.[i];
    if (!m) return '';

    // The server's own word for "admission denied, re-queued": the agent is busy,
    // with this thread's earlier turn or with work in another one.
    if (m.runStatus === 'waiting') return QUEUED_BEHIND_LABEL;

    // `queued` means only "dispatched". It means "behind something" exactly when
    // an earlier turn in this thread is still live.
    if (m.runStatus === 'queued') {
        for (let p = 0; p < i; p++) {
            const prev = messages[p];
            if (prev.role === 'assistant' && prev.streaming) return QUEUED_BEHIND_LABEL;
        }
    }

    return '';
}
