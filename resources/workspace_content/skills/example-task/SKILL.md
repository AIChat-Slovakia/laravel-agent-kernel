---
name: example-task
description: Worked example of a skill — research a topic and write up what was actually found. Copy this file to start your own.
---

# Example task: research a topic and write it up

This skill is a working template. Copy the directory, rename it, replace the body.
It is listed in the skill menu, so an agent can load it and follow it end to end —
which is the point: a skeleton whose skill loader has nothing to load proves nothing.

## How a skill is found and loaded

- The directory name is the skill name. `resources/workspace_content/skills/<name>/SKILL.md`.
- The frontmatter `description` above is what appears in the agent's skill menu. It
  is the ONLY thing the agent sees before deciding to load this skill, so write it as
  a trigger — what task this covers — not as a title.
- The body is fetched on demand via `load_skill`. It is never inlined into the
  prompt, so length here is cheap. Detail belongs in the body, brevity in the
  description.

## Steps

1. **Set a goal.** Call `set_goal` with the topic and the deliverable.

2. **Check what you already know.** `kb_search` the topic. If you have researched it
   before, start from that rather than repeating the work — and say in your answer
   that you did.

3. **Search, then read.** `web_search` to find candidate sources, then `web_fetch`
   the specific ones worth reading. Both are budgeted per turn, so choose before you
   fetch; do not fetch everything the search returned.

4. **Record findings as you go**, not at the end. `kb_append` to a document named for
   the topic. A turn that dies at step 5 should still leave the research behind.

5. **Write up what you found.** For each claim, name the source. If you could not
   verify something, say that explicitly rather than omitting it — an unmarked gap
   reads as "nothing to report there", which is a different and false claim.

6. **Tick the todos off** with `update_todo` as you go, and finish with either the
   write-up in your reply or a file via `deliver_file`.

## What "done" means

- Every factual claim traces to a source you actually fetched.
- Anything you could not verify is called out as unverified.
- The research is in the knowledge base, so the next turn does not repeat it.

## What not to do

- Do not fill a gap with a plausible value. A number you inferred, presented like a
  number you found, is the most expensive mistake available here — it survives review
  precisely because it reads correctly.
- Do not report a failed fetch as an empty result. "The page did not load" and "the
  page had nothing" lead to different next actions.
