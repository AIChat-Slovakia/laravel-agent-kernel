---
title: "Your headline: the part after the colon turns pink"
excerpt: "One or two sentences shown on the blog index card and used as the meta description if you do not set one."
date: 2026-01-01
author: "Marek Režo"
author_role: "Founder, Selzee"
author_url: "https://www.linkedin.com/in/marek-rezo-2585902b5/"   # byline links here + feeds author schema
category: "Playbook · Creative ops"   # format: "Primary · Subcategory"
title_accent: "exact substring at the END of the title to render in pink"
read_minutes: 6            # omit to auto-estimate from word count
# Optional overrides:
# meta_title: "Concise <title> tag, <= 70 chars (set this if title is long)"
# cover: /images/blog/your-cover.jpg    # leave unset: house style is no cover
# description: "custom <meta> description under 155 chars"
# draft: true                # hidden in production, visible locally
---

## House structure (match the golden standard on every post)

Design is identical on every post (one template + `.blog-prose`), so posts only
diverge in *structure*. Keep that consistent too. The golden standard is
[`short-form-video-ads-system`](/blog/short-form-video-ads-system); match its shape:

- **Front matter is not optional here:** always set `title_accent` (the exact
  pink substring, do not rely on a colon auto-split), a `category` in
  `Primary · Subcategory` form, and `read_minutes`.
- **Headings are question-led or benefit-led**, e.g. "How long should a video ad
  be?", not a numbered listicle ("1. ...", "2. ..."). Question headings win
  featured snippets and answer-engine prompts.
- **Section arc:** problem-framing intro → body (`##` sections, each with `###`
  sub-sections) → a dedicated **"How Selzee runs..."** product section → an
  **FAQ** section (4-6 `###` questions) → short closing CTA.
- **3 to 4 inline images**, hosted locally (see below). No cover image.

## Rendering (handled for you, never touch design)

Write the article in plain markdown. Everything below is handled the same way on
every post:

- **Headings** (`##`, `###`) automatically get a Table of Contents and anchor
  links. Do NOT write your own "Table of Contents" section, it is stripped.
- **Tables** (GitHub markdown pipe tables) render as brutalist tables and scroll
  on mobile.
- **Blockquotes** (`> ...`) render as pink-accent callout boxes.
- **Images**: put files in `public/images/blog/` and reference `/images/blog/x.jpg`.
- **Links**: use relative paths for internal pages (`/ad-testing-tools`); external
  links open in a new tab automatically.
- **Video**: see below. Never paste an `<iframe>`, raw HTML is stripped.

## Video embeds

Put the shortcode on its own line, nothing else in the paragraph:

```
[video: z4UAXut0kCA "How to test Facebook ads post Andromeda update"]
```

The id is the 11 characters after `v=` in the YouTube URL. The title is required,
it becomes the caption and the button's accessible name. Straight or curly quotes
both work, so a title pasted out of YouTube is fine.

If the shortcode shows up as literal text on the page, one of these is true: the id
is not 11 valid characters, the title is missing, the title contains a quote
character (of any style — the quotes delimit it, so it cannot contain one), or the
title contains markdown. Those all fail visibly on purpose rather than shipping a
half-built player.

**Two steps, both needed:**

1. `php artisan blog:video-poster z4UAXut0kCA` downloads the poster frame and
   writes `video-<id>.{jpg,webp,avif}` into `public/images/blog/`. Commit all three.
2. Add the shortcode to the post.

Skip step 1 and the embed does **not** look obviously broken — the poster's `alt`
is empty and the button is black, so you get a black box with a working play
button, which reads as a dark thumbnail. `BlogVideoEmbedTest` fails the build for
this rather than trusting anyone to spot it.

**Why a shortcode and not an iframe.** A bare YouTube embed pulls several hundred
KB of third-party JS into the page as soon as it scrolls into view. The shortcode
renders a self-hosted poster plus a play button, and the real player is only
injected on click, so a post with a video costs nothing until a reader wants it.

**Editorial:** Outrank puts a video in nearly every draft it generates, and it
picks them itself. Watch the channel and confirm the video does not contradict the
article before you keep it. We do not emit `VideoObject` schema for these, that
markup is for video we publish.

## Internal linking (REQUIRED, this is a rule)

Every post must be wired into the site, not shipped as an SEO orphan:

- **Outbound (enforced by a test):** link out to **at least 2** relevant internal
  pages from the body (aim for 2-4) — other blog posts, SEO pages, tools, or the
  homepage. `BlogTest::test_every_post_links_out_to_at_least_two_internal_pages`
  fails the build if a post has fewer than 2.
- **Inbound (manual checklist):** give the new post **1-3 inbound contextual
  links** from existing relevant pages (a sibling blog post, and/or a related SEO
  page's "Keep exploring" block). The blog index + sitemap link it automatically,
  but those inbound contextual links are what actually move rankings.

## Slug rules (SEO)

Keep the filename short and keyword-first: no dates, no stop-word bloat
(`short-form-video-ads-system.md`, not `winning-...-2026-system.md`). The
filename is the URL.

## Pre-publish checklist (run every post through this)

**CI-enforced (red build if you skip):**

- [ ] **>= 2 internal links** in the body (`BlogTest`).
- [ ] **No em dash** (U+2014) anywhere (`SitemapNoEmDashTest`, runs on every
      sitemap URL incl. this post).
- [ ] **SEO-health guardrail** passes for the new URL (`SeoHealthGuardrailTest`,
      driven off the live sitemap).

**Not auto-caught, so it is on you:**

- [ ] **No en dash either** (U+2013, e.g. `Low–Moderate`). The test only catches
      em dashes. Use commas, or "to" for ranges.
- [ ] **Internal links actually resolve.** The test counts links, it does not
      verify the target exists. Confirm each `/path` is a real page.

**Editorial gate (all 5 or it does not ship):**

1. **Practitioner voice** — reads like a real growth operator wrote it, not AI filler.
2. **Concrete over generic** — at least one real framework, number, or specific scenario per section.
3. **Product accuracy** — every Selzee claim is true. Selzee does briefs, test plans, creator matches, verdict loops. Do not invent features.
4. **Right funnel stage** — TOFU (awareness/authority). KEEP: paid social, Meta/FB/TikTok ads, ad creative, creative testing, ad copy, ad fatigue, UGC, DTC, performance marketing, creative analytics. DROP: team/HR/productivity/generic SaaS ops, and "vs"/commercial-intent pages (those are Orchory `/resources`).
5. **LinkedIn test** — the core idea could be a post Marek would put his name on.

**Sources:** cite credible primary sources only (Motion Creative Benchmarks, Meta docs, Triple Whale, Northbeam, Varos). Never SEO content farms. Attribute all borrowed data clearly, never imply it is Selzee's own, and add one "what this means for a DTC brand" line after each stat.

## Workflow / branching

Branch off `origin/main`, work in selzee-openclaw, never commit on main. Do **not**
open the PR without Marek's go-ahead.

To publish: drop this file in `resources/content/blog/` named `your-slug.md`
(the filename is the URL: `/blog/your-slug`). That is the whole workflow.
