<?php

declare(strict_types=1);

namespace App\Queue;

/**
 * The criticality tier of a job's reliability profile (ADR-0041 §D) — the
 * primary axis, answering "what happens when retries are exhausted?". Declared
 * independently of the Lane (the Crucial lane holds both page-worthy billing
 * jobs and merely-degrade nudges). Fixes exactly two things: dead-letter
 * routing and alerting loudness (§E).
 *
 * ## The rule (ENG-909)
 *
 * > **`Tier` is a claim about USER IMPACT when retries are exhausted — not a claim
 * > by a job about how important it feels.**
 *
 * This became load-bearing with ADR-0045: Critical and Standard page, BestEffort
 * goes to the digest. Before the audit the declarations were self-asserted and had
 * never been checked, which mattered because the single largest failure stream on the
 * platform (`AnalyzeCreative`, 27/month, 69% of all failures) is labelled in a way
 * that keeps it silent.
 *
 * To classify a new job, answer one question and write the answer down: **when this
 * job exhausts its retries, what does the user see?**
 *
 *  - `Critical`    — a tenant is broken or money moves wrongly. Provisioning,
 *                    suspend/resume, billing state.
 *  - `Standard`    — a feature the user is waiting for silently never arrives, or
 *                    an action they requested silently did not happen.
 *  - `BestEffort`  — output is present but poorer, and the operator's honest action
 *                    is batch triage rather than an interrupt. Also: anything whose
 *                    user impact is genuinely nil (internal ops pings, spend
 *                    reconciliation).
 *
 * Two findings from the audit worth not re-deriving:
 *
 *  1. **"The code swallows the failure" is not a justification for BestEffort.** That
 *     is what the declaration used to track, and it is a statement about the call
 *     site, not about the user. Several jobs were BestEffort for that reason and turn
 *     out to be defensible for a different one.
 *  2. **When absence is indistinguishable from the legitimate empty case, it is
 *     BestEffort** — an operator cannot act on an alert they cannot verify.
 *     `FetchTrustpilotReviews` is the clean example: trustpilot.com 403s bot traffic,
 *     so "no quotes" and "this brand has no reviews" look identical.
 *
 * The full audited table is pinned in {@see \Tests\Unit\Queue\TierDeclarationAuditTest},
 * which fails when a tier changes or a job is added — so classification stays a
 * decision someone made rather than a default someone inherited.
 */
enum Tier: string
{
    case Critical = 'critical';
    case Standard = 'standard';
    case BestEffort = 'best-effort';
}
